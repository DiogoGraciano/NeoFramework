<?php
declare(strict_types=1);

namespace NeoFramework\QueueSqs\Tests;

use DateTimeImmutable;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use NeoFramework\Core\Jobs\Entity\JobEntity;
use NeoFramework\Core\Jobs\Interfaces\Client;
use NeoFramework\Core\Testing\FakeClock;
use NeoFramework\QueueSqs\SqsConfig;
use NeoFramework\QueueSqs\SqsException;
use NeoFramework\QueueSqs\SqsQueueClient;
use NeoFramework\QueueSqs\SqsSigV4Signer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

final class StubSqsHttpClient implements ClientInterface
{
    /** @var list<ResponseInterface|Throwable> */
    private array $responses;

    /** @var list<RequestInterface> */
    public array $requests = [];

    /**
     * @param list<ResponseInterface|Throwable> $responses
     */
    public function __construct(array $responses = [])
    {
        $this->responses = $responses;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;

        if ($this->responses === []) {
            return new Response(200, ['Content-Type' => 'application/x-amz-json-1.0'], '{}');
        }

        $next = array_shift($this->responses);
        if ($next instanceof Throwable) {
            throw $next;
        }

        return $next;
    }
}

final class StubPsr18Exception extends RuntimeException implements ClientExceptionInterface {}

final class SqsQueueClientTest extends TestCase
{
    private const int FIXED_TIME = 1_700_000_000; // 2023-11-14T22:13:20Z

    public function testImplementsNeoFrameworkClientInterface(): void
    {
        $client = new SqsQueueClient($this->makeConfig(), new StubSqsHttpClient(), new FakeClock(self::FIXED_TIME));

        self::assertInstanceOf(Client::class, $client);
    }

    public function testSigV4SignerProducesDeterministicSignatureWithAndWithoutSessionToken(): void
    {
        $clock = new FakeClock(self::FIXED_TIME);
        $config = $this->makeConfig(sessionToken: 'FwoGZXIvYXdzEBYaDToken');
        $signer = new SqsSigV4Signer($config, $clock);

        $url = 'https://sqs.us-east-1.amazonaws.com/';
        $target = 'AmazonSQS.SendMessage';
        $payload = '{"QueueUrl":"https://sqs.us-east-1.amazonaws.com/123456789012/default","MessageBody":"{}","DelaySeconds":0}';

        $headers = $signer->sign($url, $target, $payload);
        $payloadHash = hash('sha256', $payload);

        self::assertSame('application/x-amz-json-1.0', $headers['Content-Type']);
        self::assertSame('AmazonSQS.SendMessage', $headers['X-Amz-Target']);
        self::assertSame('20231114T221320Z', $headers['X-Amz-Date']);
        self::assertSame($payloadHash, $headers['X-Amz-Content-Sha256']);
        self::assertSame('FwoGZXIvYXdzEBYaDToken', $headers['X-Amz-Security-Token']);

        $canonicalHeaders = "content-type:application/x-amz-json-1.0\n"
            . "host:sqs.us-east-1.amazonaws.com\n"
            . "x-amz-content-sha256:{$payloadHash}\n"
            . "x-amz-date:20231114T221320Z\n"
            . "x-amz-security-token:FwoGZXIvYXdzEBYaDToken\n"
            . "x-amz-target:AmazonSQS.SendMessage\n";
        $signedHeaders = 'content-type;host;x-amz-content-sha256;x-amz-date;x-amz-security-token;x-amz-target';
        $canonicalRequest = "POST\n/\n\n{$canonicalHeaders}\n{$signedHeaders}\n{$payloadHash}";
        $scope = '20231114/us-east-1/sqs/aws4_request';
        $stringToSign = "AWS4-HMAC-SHA256\n20231114T221320Z\n{$scope}\n" . hash('sha256', $canonicalRequest);
        $expectedSignature = $this->deriveSigV4Signature('wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', '20231114', 'us-east-1', $stringToSign);

        self::assertSame(
            "AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/{$scope}, SignedHeaders={$signedHeaders}, Signature={$expectedSignature}",
            $headers['Authorization'],
        );

        $noTokenSigner = new SqsSigV4Signer($this->makeConfig(sessionToken: null), $clock);
        $noTokenHeaders = $noTokenSigner->sign($url, $target, $payload);
        self::assertArrayNotHasKey('X-Amz-Security-Token', $noTokenHeaders);
        self::assertStringContainsString(
            'SignedHeaders=content-type;host;x-amz-content-sha256;x-amz-date;x-amz-target,',
            $noTokenHeaders['Authorization'],
        );
    }

    public function testCustomEndpointForLocalStackUsesConfiguredHostAndPort(): void
    {
        $http = new StubSqsHttpClient([
            new Response(200, [], '{"MessageId":"local-1"}'),
        ]);
        $config = new SqsConfig(
            region: 'us-east-1',
            accessKeyId: 'test',
            secretAccessKey: 'test',
            queueUrlPrefix: 'http://localhost:4566/000000000000',
            endpoint: 'http://localhost:4566',
        );
        $client = new SqsQueueClient($config, $http, new FakeClock(self::FIXED_TIME));

        $job = (new JobEntity('App\\Jobs\\SyncOrder', ['id' => 10]))->setId('job_local');
        self::assertTrue($client->enqueue($job, 'orders'));

        self::assertCount(1, $http->requests);
        $request = $http->requests[0];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('http://localhost:4566/', (string) $request->getUri());
        self::assertSame('localhost:4566', $request->getHeaderLine('Host'));
        self::assertSame('application/x-amz-json-1.0', $request->getHeaderLine('Content-Type'));
        self::assertSame('AmazonSQS.SendMessage', $request->getHeaderLine('X-Amz-Target'));

        $body = $this->decodeBody($request);
        self::assertSame('http://localhost:4566/000000000000/orders', $body['QueueUrl']);
        self::assertSame(0, $body['DelaySeconds']);
    }

    public function testEnqueueImmediateAndFutureScheduledJobs(): void
    {
        $clock = new FakeClock(self::FIXED_TIME);
        $http = new StubSqsHttpClient([
            new Response(200, [], '{"MessageId":"msg-1"}'),
            new Response(200, [], '{"MessageId":"msg-2"}'),
        ]);
        $client = new SqsQueueClient($this->makeConfig(), $http, $clock);

        $immediate = (new JobEntity('App\\Jobs\\ImmediateJob', ['x' => 1]))->setId('job_1');
        self::assertTrue($client->enqueue($immediate, 'emails'));
        self::assertSame('pending', $immediate->getStatus());

        $future = (new JobEntity(
            'App\\Jobs\\FutureJob',
            ['x' => 2],
            (new DateTimeImmutable())->setTimestamp(self::FIXED_TIME + 120),
        ))->setId('job_2');
        self::assertTrue($client->enqueue($future, 'emails'));
        self::assertSame('scheduled', $future->getStatus());

        self::assertCount(2, $http->requests);

        $firstBody = $this->decodeBody($http->requests[0]);
        self::assertSame('AmazonSQS.SendMessage', $http->requests[0]->getHeaderLine('X-Amz-Target'));
        self::assertSame('https://sqs.us-east-1.amazonaws.com/123456789012/emails', $firstBody['QueueUrl']);
        self::assertSame(0, $firstBody['DelaySeconds']);
        $decodedImmediate = JobEntity::fromJson($firstBody['MessageBody']);
        self::assertSame('job_1', $decodedImmediate->getId());
        self::assertSame('pending', $decodedImmediate->getStatus());

        $secondBody = $this->decodeBody($http->requests[1]);
        self::assertSame(120, $secondBody['DelaySeconds']);
        $decodedFuture = JobEntity::fromJson($secondBody['MessageBody']);
        self::assertSame('job_2', $decodedFuture->getId());
        self::assertSame('scheduled', $decodedFuture->getStatus());
    }

    #[DataProvider('scheduleDelayProvider')]
    public function testScheduleJobComputesAndCapsDelaySecondsAt900(int $offsetSeconds, int $expectedDelay): void
    {
        $clock = new FakeClock(self::FIXED_TIME);
        $http = new StubSqsHttpClient([new Response(200, [], '{"MessageId":"msg-sched"}')]);
        $client = new SqsQueueClient($this->makeConfig(), $http, $clock);

        $job = (new JobEntity(
            'App\\Jobs\\ScheduledJob',
            [],
            (new DateTimeImmutable())->setTimestamp(self::FIXED_TIME + $offsetSeconds),
        ))->setId('job_sched');

        self::assertTrue($client->scheduleJob($job, 'default'));

        $body = $this->decodeBody($http->requests[0]);
        self::assertSame('AmazonSQS.SendMessage', $http->requests[0]->getHeaderLine('X-Amz-Target'));
        self::assertSame($expectedDelay, $body['DelaySeconds']);
    }

    /**
     * @return iterable<string, array{0: int, 1: int}>
     */
    public static function scheduleDelayProvider(): iterable
    {
        yield 'past schedule clamps to zero' => [-600, 0];
        yield 'immediate schedule is zero' => [0, 0];
        yield 'within sqs limit' => [300, 300];
        yield 'at sqs limit' => [900, 900];
        yield 'above sqs limit caps at 900' => [3600, 900];
    }

    public function testDequeueTracksReceiptHandleAndMarkAsCompletedDeletesMessage(): void
    {
        $storedJob = (new JobEntity('App\\Jobs\\ProcessInvoice', ['invoice' => 99]))
            ->setId('job_99')
            ->setAttempts(1);

        $http = new StubSqsHttpClient([
            new Response(200, [], '{}'),
            new Response(200, [], json_encode([
                'Messages' => [
                    [
                        'MessageId' => 'sqs-msg-99',
                        'ReceiptHandle' => 'rh-abc-123',
                        'Body' => $storedJob->toJson(),
                    ],
                ],
            ], JSON_THROW_ON_ERROR)),
            new Response(200, [], '{}'),
        ]);

        $config = $this->makeConfig(visibilityTimeout: 45, waitTimeSeconds: 10);
        $client = new SqsQueueClient($config, $http, new FakeClock(self::FIXED_TIME));

        self::assertNull($client->dequeue('billing'));

        $dequeued = $client->dequeue('billing');
        self::assertInstanceOf(JobEntity::class, $dequeued);
        self::assertSame('job_99', $dequeued->getId());
        self::assertSame('App\\Jobs\\ProcessInvoice', $dequeued->getClass());
        self::assertSame(['invoice' => 99], $dequeued->getArgs());
        self::assertSame(1, $dequeued->getAttempts());
        self::assertSame('processing', $dequeued->getStatus());
        self::assertSame('rh-abc-123', $client->receiptHandleFor('job_99'));

        $receivePayload = $this->decodeBody($http->requests[1]);
        self::assertSame('AmazonSQS.ReceiveMessage', $http->requests[1]->getHeaderLine('X-Amz-Target'));
        self::assertSame('https://sqs.us-east-1.amazonaws.com/123456789012/billing', $receivePayload['QueueUrl']);
        self::assertSame(1, $receivePayload['MaxNumberOfMessages']);
        self::assertSame(10, $receivePayload['WaitTimeSeconds']);
        self::assertSame(45, $receivePayload['VisibilityTimeout']);

        self::assertTrue($client->markAsCompleted($dequeued, 'done'));
        self::assertSame('completed', $dequeued->getStatus());
        self::assertSame('done', $dequeued->getResult());
        self::assertNull($client->receiptHandleFor('job_99'));

        $deletePayload = $this->decodeBody($http->requests[2]);
        self::assertSame('AmazonSQS.DeleteMessage', $http->requests[2]->getHeaderLine('X-Amz-Target'));
        self::assertSame('https://sqs.us-east-1.amazonaws.com/123456789012/billing', $deletePayload['QueueUrl']);
        self::assertSame('rh-abc-123', $deletePayload['ReceiptHandle']);

        // Calling unlock after completion must not send ChangeMessageVisibility for the deleted handle
        self::assertTrue($client->unlock('job_99'));
        self::assertCount(3, $http->requests);

        // Completing a job with no tracked ReceiptHandle returns false
        $untracked = (new JobEntity('App\\Jobs\\Untracked'))->setId('job_missing');
        self::assertFalse($client->markAsCompleted($untracked));
    }

    public function testMarkAsFailedSendsToDlqAndDeletesOriginalMessage(): void
    {
        $job = (new JobEntity('App\\Jobs\\ChargeCard', ['order' => 501]))
            ->setId('job_fail_1')
            ->setAttempts(3);

        $http = new StubSqsHttpClient([
            new Response(200, [], json_encode([
                'Messages' => [
                    [
                        'MessageId' => 'sqs-fail-1',
                        'ReceiptHandle' => 'rh-fail-1',
                        'Body' => $job->toJson(),
                    ],
                ],
            ], JSON_THROW_ON_ERROR)),
            new Response(200, [], '{"MessageId":"dlq-msg-1"}'),
            new Response(200, [], '{}'),
        ]);

        $client = new SqsQueueClient($this->makeConfig(deadLetterQueueSuffix: '-dlq'), $http, new FakeClock(self::FIXED_TIME));
        $dequeued = $client->dequeue('payments');
        self::assertNotNull($dequeued);

        self::assertTrue($client->markAsFailed($dequeued, 'Gateway timeout', 'payments'));
        self::assertSame('failed', $dequeued->getStatus());
        self::assertSame('Gateway timeout', $dequeued->getError());
        self::assertNull($client->receiptHandleFor('job_fail_1'));

        self::assertCount(3, $http->requests);

        $dlqRequest = $http->requests[1];
        self::assertSame('AmazonSQS.SendMessage', $dlqRequest->getHeaderLine('X-Amz-Target'));
        $dlqSend = $this->decodeBody($dlqRequest);
        self::assertSame('https://sqs.us-east-1.amazonaws.com/123456789012/payments-dlq', $dlqSend['QueueUrl']);
        self::assertSame(0, $dlqSend['DelaySeconds']);

        $dlqMessage = json_decode($dlqSend['MessageBody'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('job_fail_1', $dlqMessage['id']);
        self::assertSame('App\\Jobs\\ChargeCard', $dlqMessage['class']);
        self::assertSame('failed', $dlqMessage['status']);
        self::assertSame('Gateway timeout', $dlqMessage['error']);
        self::assertSame('payments', $dlqMessage['originalQueue']);
        self::assertSame('2023-11-14T22:13:20+00:00', $dlqMessage['failedAt']);

        $deleteRequest = $http->requests[2];
        self::assertSame('AmazonSQS.DeleteMessage', $deleteRequest->getHeaderLine('X-Amz-Target'));
        $deleteBody = $this->decodeBody($deleteRequest);
        self::assertSame('https://sqs.us-east-1.amazonaws.com/123456789012/payments', $deleteBody['QueueUrl']);
        self::assertSame('rh-fail-1', $deleteBody['ReceiptHandle']);
    }

    public function testMarkAsFailedWithoutDlqSuffixOnlyDeletesOriginalMessage(): void
    {
        $job = (new JobEntity('App\\Jobs\\NoDlqJob'))->setId('job_nodlq');
        $http = new StubSqsHttpClient([
            new Response(200, [], json_encode([
                'Messages' => [
                    [
                        'MessageId' => 'sqs-1',
                        'ReceiptHandle' => 'rh-nodlq',
                        'Body' => $job->toJson(),
                    ],
                ],
            ], JSON_THROW_ON_ERROR)),
            new Response(200, [], '{}'),
        ]);

        $client = new SqsQueueClient($this->makeConfig(deadLetterQueueSuffix: null), $http, new FakeClock(self::FIXED_TIME));
        $dequeued = $client->dequeue('default');
        self::assertNotNull($dequeued);

        self::assertTrue($client->markAsFailed($dequeued, 'Permanent error', 'default'));
        self::assertCount(2, $http->requests);
        self::assertSame('AmazonSQS.DeleteMessage', $http->requests[1]->getHeaderLine('X-Amz-Target'));
    }

    public function testDequeueThrowsSqsExceptionOnInvalidMessagePayload(): void
    {
        $http = new StubSqsHttpClient([
            new Response(200, [], '{"Messages":[{"MessageId":"1","ReceiptHandle":"rh-1","Body":"not-json"}]}'),
            new Response(200, [], '{"Messages":[{"MessageId":"2","Body":"{}"}]}'),
        ]);

        $client = new SqsQueueClient($this->makeConfig(), $http, new FakeClock(self::FIXED_TIME));

        try {
            $client->dequeue();
            self::fail('Expected SqsException on corrupt job JSON.');
        } catch (SqsException $e) {
            self::assertStringContainsString('JobEntity', $e->getMessage());
        }

        try {
            $client->dequeue();
            self::fail('Expected SqsException on missing ReceiptHandle.');
        } catch (SqsException $e) {
            self::assertStringContainsString('ReceiptHandle', $e->getMessage());
        }
    }

    #[DataProvider('retryDelayProvider')]
    public function testRetryCalculatesExponentialBackoffAndDeletesOldReceiptHandle(
        int $baseDelay,
        int $maxDelay,
        int $initialAttempts,
        int $explicitAttempts,
        int $expectedAttempts,
        int $expectedDelay,
    ): void {
        $job = (new JobEntity('App\\Jobs\\WebhookJob'))
            ->setId('job_retry')
            ->setAttempts($initialAttempts);

        $http = new StubSqsHttpClient([
            new Response(200, [], json_encode([
                'Messages' => [
                    [
                        'MessageId' => 'sqs-retry-1',
                        'ReceiptHandle' => 'rh-old-retry',
                        'Body' => $job->toJson(),
                    ],
                ],
            ], JSON_THROW_ON_ERROR)),
            new Response(200, [], '{"MessageId":"sqs-retry-2"}'),
            new Response(200, [], '{}'),
        ]);

        $config = $this->makeConfig(baseRetryDelaySeconds: $baseDelay, maxRetryDelaySeconds: $maxDelay);
        $client = new SqsQueueClient($config, $http, new FakeClock(self::FIXED_TIME));

        $dequeued = $client->dequeue('webhooks');
        self::assertNotNull($dequeued);

        self::assertTrue($client->retry($dequeued, 'webhooks', $explicitAttempts));
        self::assertSame($expectedAttempts, $dequeued->getAttempts());
        self::assertSame('pending', $dequeued->getStatus());
        self::assertNull($client->receiptHandleFor('job_retry'));

        self::assertCount(3, $http->requests);

        $sendRequest = $http->requests[1];
        self::assertSame('AmazonSQS.SendMessage', $sendRequest->getHeaderLine('X-Amz-Target'));
        $sendBody = $this->decodeBody($sendRequest);
        self::assertSame('https://sqs.us-east-1.amazonaws.com/123456789012/webhooks', $sendBody['QueueUrl']);
        self::assertSame($expectedDelay, $sendBody['DelaySeconds']);
        self::assertSame($expectedAttempts, JobEntity::fromJson($sendBody['MessageBody'])->getAttempts());

        $deleteRequest = $http->requests[2];
        self::assertSame('AmazonSQS.DeleteMessage', $deleteRequest->getHeaderLine('X-Amz-Target'));
        $deleteBody = $this->decodeBody($deleteRequest);
        self::assertSame('rh-old-retry', $deleteBody['ReceiptHandle']);
    }

    /**
     * @return iterable<string, array{0: int, 1: int, 2: int, 3: int, 4: int, 5: int}>
     */
    public static function retryDelayProvider(): iterable
    {
        yield 'first retry increments to 1' => [5, 900, 0, 0, 1, 5];
        yield 'second retry increments to 2' => [5, 900, 1, 0, 2, 10];
        yield 'third retry increments to 3' => [5, 900, 2, 0, 3, 20];
        yield 'explicit attempts 5' => [5, 900, 0, 5, 5, 80];
        yield 'capped by maxRetryDelaySeconds' => [5, 60, 0, 6, 6, 60];
        yield 'capped at sqs maximum 900 for large attempts' => [5, 900, 0, 50, 50, 900];
        yield 'zero base delay stays zero even on huge attempts' => [0, 900, 0, 5000, 5000, 0];
    }

    public function testLockAndUnlockUseChangeMessageVisibilityWhenReceiptHandleExists(): void
    {
        $job = (new JobEntity('App\\Jobs\\LongJob'))->setId('job_lock');
        $http = new StubSqsHttpClient([
            new Response(200, [], json_encode([
                'Messages' => [
                    [
                        'MessageId' => 'sqs-lock-1',
                        'ReceiptHandle' => 'rh-lock-1',
                        'Body' => $job->toJson(),
                    ],
                ],
            ], JSON_THROW_ON_ERROR)),
            new Response(200, [], '{}'),
            new Response(200, [], '{}'),
        ]);

        $client = new SqsQueueClient($this->makeConfig(), $http, new FakeClock(self::FIXED_TIME));
        $dequeued = $client->dequeue('heavy');
        self::assertNotNull($dequeued);

        self::assertTrue($client->lock('job_lock', 120));
        self::assertTrue($client->unlock('job_lock'));

        self::assertCount(3, $http->requests);

        $lockRequest = $http->requests[1];
        self::assertSame('AmazonSQS.ChangeMessageVisibility', $lockRequest->getHeaderLine('X-Amz-Target'));
        self::assertSame([
            'QueueUrl' => 'https://sqs.us-east-1.amazonaws.com/123456789012/heavy',
            'ReceiptHandle' => 'rh-lock-1',
            'VisibilityTimeout' => 120,
        ], $this->decodeBody($lockRequest));

        $unlockRequest = $http->requests[2];
        self::assertSame('AmazonSQS.ChangeMessageVisibility', $unlockRequest->getHeaderLine('X-Amz-Target'));
        self::assertSame([
            'QueueUrl' => 'https://sqs.us-east-1.amazonaws.com/123456789012/heavy',
            'ReceiptHandle' => 'rh-lock-1',
            'VisibilityTimeout' => 0,
        ], $this->decodeBody($unlockRequest));
    }

    public function testLockAndUnlockFallbackToLocalTtlMapWithoutReceiptHandle(): void
    {
        $clock = new FakeClock(self::FIXED_TIME);
        $http = new StubSqsHttpClient();
        $client = new SqsQueueClient($this->makeConfig(), $http, $clock);

        self::assertTrue($client->lock('job_local_1', 30));
        self::assertFalse($client->lock('job_local_1', 30));

        $clock->advance(29);
        self::assertFalse($client->lock('job_local_1', 30));

        $clock->advance(1);
        self::assertTrue($client->lock('job_local_1', 30));

        self::assertTrue($client->unlock('job_local_1'));
        self::assertTrue($client->lock('job_local_1', 30));

        self::assertCount(0, $http->requests);
    }

    public function testSizeClearAndUnsupportedListingMethods(): void
    {
        $jobDefault = (new JobEntity('App\\Jobs\\DefaultJob'))->setId('job_d');
        $jobOther = (new JobEntity('App\\Jobs\\OtherJob'))->setId('job_o');

        $http = new StubSqsHttpClient([
            new Response(200, [], json_encode([
                'Messages' => [
                    ['MessageId' => 'm1', 'ReceiptHandle' => 'rh-d', 'Body' => $jobDefault->toJson()],
                ],
            ], JSON_THROW_ON_ERROR)),
            new Response(200, [], json_encode([
                'Messages' => [
                    ['MessageId' => 'm2', 'ReceiptHandle' => 'rh-o', 'Body' => $jobOther->toJson()],
                ],
            ], JSON_THROW_ON_ERROR)),
            new Response(200, [], '{"Attributes":{"ApproximateNumberOfMessages":"7"}}'),
            new Response(200, [], '{"Attributes":{"ApproximateNumberOfMessages":"3"}}'),
            new Response(200, [], '{}'),
        ]);

        $client = new SqsQueueClient($this->makeConfig(), $http, new FakeClock(self::FIXED_TIME));
        $client->dequeue('default');
        $client->dequeue('other');

        self::assertSame(7, $client->size('default'));
        $sizePayload = $this->decodeBody($http->requests[2]);
        self::assertSame('AmazonSQS.GetQueueAttributes', $http->requests[2]->getHeaderLine('X-Amz-Target'));
        self::assertSame('https://sqs.us-east-1.amazonaws.com/123456789012/default', $sizePayload['QueueUrl']);
        self::assertSame(['ApproximateNumberOfMessages'], $sizePayload['AttributeNames']);

        self::assertSame(3, $client->clear('default'));
        self::assertSame('AmazonSQS.PurgeQueue', $http->requests[4]->getHeaderLine('X-Amz-Target'));
        self::assertSame([
            'QueueUrl' => 'https://sqs.us-east-1.amazonaws.com/123456789012/default',
        ], $this->decodeBody($http->requests[4]));

        // Only handles from the cleared queue were removed
        self::assertNull($client->receiptHandleFor('job_d'));
        self::assertSame('rh-o', $client->receiptHandleFor('job_o'));

        self::assertSame([], $client->getJobs('default'));
        self::assertSame([], $client->getDueJobs('default'));
        self::assertSame(0, $client->migrateScheduledJobs('default'));
    }

    #[DataProvider('awsErrorResponseProvider')]
    public function testThrowsSqsExceptionOnHttpErrorResponses(
        int $statusCode,
        array $headers,
        string $body,
        ?string $expectedCode,
        string $expectedMessagePart,
    ): void {
        $http = new StubSqsHttpClient([
            new Response($statusCode, $headers, $body),
        ]);
        $client = new SqsQueueClient($this->makeConfig(), $http, new FakeClock(self::FIXED_TIME));

        try {
            $client->size('missing');
            self::fail('Expected SqsException.');
        } catch (SqsException $e) {
            self::assertSame($statusCode, $e->statusCode);
            self::assertSame($expectedCode, $e->awsCode);
            self::assertSame($body, $e->responseBody);
            self::assertStringContainsString($expectedMessagePart, $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{0: int, 1: array<string, string>, 2: string, 3: ?string, 4: string}>
     */
    public static function awsErrorResponseProvider(): iterable
    {
        yield '400 namespaced json type' => [
            400,
            [],
            '{"__type":"com.amazonaws.sqs#QueueDoesNotExist","message":"The specified queue does not exist."}',
            'QueueDoesNotExist',
            'The specified queue does not exist.',
        ];
        yield '403 access denied with code field' => [
            403,
            [],
            '{"code":"AccessDeniedException","Message":"User is not authorized to perform sqs:GetQueueAttributes."}',
            'AccessDeniedException',
            'not authorized',
        ];
        yield '500 internal error with header type' => [
            500,
            ['X-Amzn-Errortype' => 'InternalError:http://internal.amazon.com/coral/'],
            'Service unavailable',
            'InternalError',
            'Service unavailable',
        ];
    }

    public function testTransportExceptionAndInvalidConfigAreRejectedCleanly(): void
    {
        $previous = new StubPsr18Exception('Connection refused');
        $http = new StubSqsHttpClient([$previous]);
        $client = new SqsQueueClient($this->makeConfig(), $http, new FakeClock(self::FIXED_TIME));

        try {
            $client->enqueue(new JobEntity('App\\Jobs\\Broken'));
            self::fail('Expected SqsException on transport failure.');
        } catch (SqsException $e) {
            self::assertSame(0, $e->statusCode);
            self::assertSame($previous, $e->getPrevious());
        }

        $cases = [
            static fn (): SqsConfig => new SqsConfig('', 'key', 'secret', 'https://sqs.us-east-1.amazonaws.com/123'),
            static fn (): SqsConfig => new SqsConfig('us-east-1', '', 'secret', 'https://sqs.us-east-1.amazonaws.com/123'),
            static fn (): SqsConfig => new SqsConfig('us-east-1', 'key', '', 'https://sqs.us-east-1.amazonaws.com/123'),
            static fn (): SqsConfig => new SqsConfig('us-east-1', 'key', 'secret', 'not-a-url'),
            static fn (): SqsConfig => new SqsConfig('us-east-1', 'key', 'secret', 'https://sqs.us-east-1.amazonaws.com/123', endpoint: 'bad-endpoint'),
            static fn (): SqsConfig => new SqsConfig('us-east-1', 'key', 'secret', 'https://sqs.us-east-1.amazonaws.com/123', visibilityTimeout: 43201),
            static fn (): SqsConfig => new SqsConfig('us-east-1', 'key', 'secret', 'https://sqs.us-east-1.amazonaws.com/123', waitTimeSeconds: 21),
            static fn (): SqsConfig => new SqsConfig('us-east-1', 'key', 'secret', 'https://sqs.us-east-1.amazonaws.com/123', baseRetryDelaySeconds: 901),
            static fn (): SqsConfig => new SqsConfig('us-east-1', 'key', 'secret', 'https://sqs.us-east-1.amazonaws.com/123', maxRetryDelaySeconds: -1),
        ];

        foreach ($cases as $factory) {
            try {
                $factory();
                self::fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function makeConfig(
        ?string $sessionToken = null,
        ?string $endpoint = null,
        int $visibilityTimeout = 60,
        int $waitTimeSeconds = 0,
        ?string $deadLetterQueueSuffix = '-dlq',
        int $baseRetryDelaySeconds = 5,
        int $maxRetryDelaySeconds = 900,
    ): SqsConfig {
        return new SqsConfig(
            region: 'us-east-1',
            accessKeyId: 'AKIAIOSFODNN7EXAMPLE',
            secretAccessKey: 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
            queueUrlPrefix: 'https://sqs.us-east-1.amazonaws.com/123456789012',
            sessionToken: $sessionToken,
            endpoint: $endpoint,
            visibilityTimeout: $visibilityTimeout,
            waitTimeSeconds: $waitTimeSeconds,
            deadLetterQueueSuffix: $deadLetterQueueSuffix,
            baseRetryDelaySeconds: $baseRetryDelaySeconds,
            maxRetryDelaySeconds: $maxRetryDelaySeconds,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeBody(RequestInterface $request): array
    {
        $decoded = json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function deriveSigV4Signature(string $secretKey, string $dateStamp, string $region, string $stringToSign): string
    {
        $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $secretKey, true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', 'sqs', $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);

        return hash_hmac('sha256', $stringToSign, $kSigning);
    }
}
