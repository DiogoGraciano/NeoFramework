<?php
declare(strict_types=1);

namespace NeoFramework\QueueSqs;

use GuzzleHttp\Client as GuzzleClient;
use JsonException;
use NeoFramework\Core\Jobs\Entity\JobEntity;
use NeoFramework\Core\Jobs\Interfaces\Client;
use NeoFramework\Core\RateLimit\ClockInterface;
use NeoFramework\Core\RateLimit\SystemClock;
use Psr\Http\Client\ClientInterface;
use Throwable;

/**
 * Cliente de filas AWS SQS sobre protocolo JSON 1.0 e assinatura SigV4 nativa.
 */
final class SqsQueueClient implements Client
{
    private const int MAX_SQS_DELAY_SECONDS = 900;
    private const int MAX_SQS_VISIBILITY_TIMEOUT = 43200;

    private readonly ClientInterface $httpClient;
    private readonly ClockInterface $clock;
    private readonly SqsSigV4Signer $signer;

    /** @var array<string, array{receiptHandle: string, queueUrl: string, queue: string}> */
    private array $receiptHandles = [];

    /** @var array<string, int> */
    private array $localLocks = [];

    public function __construct(
        private readonly SqsConfig $config,
        ?ClientInterface $httpClient = null,
        ?ClockInterface $clock = null,
    ) {
        $this->httpClient = $httpClient ?? new GuzzleClient();
        $this->clock = $clock ?? new SystemClock();
        $this->signer = new SqsSigV4Signer($this->config, $this->clock);
    }

    public function enqueue(JobEntity $job, string $queue = 'default'): bool
    {
        $schedule = $job->getSchedule();
        if ($schedule !== null && $schedule->getTimestamp() > $this->clock->now()) {
            return $this->scheduleJob($job, $queue);
        }

        $job->setStatus('pending');

        $this->callSqs('SendMessage', [
            'QueueUrl' => $this->config->queueUrl($queue),
            'MessageBody' => $job->toJson(),
            'DelaySeconds' => 0,
        ]);

        return true;
    }

    public function scheduleJob(JobEntity $job, string $queue = 'default'): bool
    {
        $schedule = $job->getSchedule();
        $scheduleTs = $schedule !== null ? $schedule->getTimestamp() : $this->clock->now();
        $delaySeconds = min(self::MAX_SQS_DELAY_SECONDS, max(0, $scheduleTs - $this->clock->now()));

        $job->setStatus('scheduled');

        $this->callSqs('SendMessage', [
            'QueueUrl' => $this->config->queueUrl($queue),
            'MessageBody' => $job->toJson(),
            'DelaySeconds' => $delaySeconds,
        ]);

        return true;
    }

    public function dequeue(string $queue = 'default'): ?JobEntity
    {
        $queueUrl = $this->config->queueUrl($queue);
        $response = $this->callSqs('ReceiveMessage', [
            'QueueUrl' => $queueUrl,
            'MaxNumberOfMessages' => 1,
            'WaitTimeSeconds' => $this->config->waitTimeSeconds,
            'VisibilityTimeout' => $this->config->visibilityTimeout,
        ]);

        $messages = $response['Messages'] ?? null;
        if (!is_array($messages) || $messages === []) {
            return null;
        }

        $message = $messages[0] ?? null;
        if (!is_array($message)) {
            throw new SqsException('SQS ReceiveMessage returned an invalid message entry.');
        }

        $body = $message['Body'] ?? null;
        $receiptHandle = $message['ReceiptHandle'] ?? null;

        if (!is_string($body) || $body === '') {
            throw new SqsException('SQS ReceiveMessage returned a message without Body.');
        }

        if (!is_string($receiptHandle) || $receiptHandle === '') {
            throw new SqsException('SQS ReceiveMessage returned a message without ReceiptHandle.');
        }

        try {
            $job = JobEntity::fromJson($body);
        } catch (Throwable $e) {
            throw new SqsException(
                sprintf('Failed to decode SQS message body into JobEntity: %s', $e->getMessage()),
                null,
                0,
                $body,
                $e,
            );
        }

        $job->setStatus('processing');

        $this->receiptHandles[$job->getId()] = [
            'receiptHandle' => $receiptHandle,
            'queueUrl' => $queueUrl,
            'queue' => $queue,
        ];

        return $job;
    }

    public function markAsCompleted(JobEntity $job, ?string $result = null): bool
    {
        $job->setStatus('completed');
        if ($result !== null) {
            $job->setResult($result);
        }

        $entry = $this->receiptHandles[$job->getId()] ?? null;
        if ($entry === null) {
            return false;
        }

        $this->callSqs('DeleteMessage', [
            'QueueUrl' => $entry['queueUrl'],
            'ReceiptHandle' => $entry['receiptHandle'],
        ]);

        unset($this->receiptHandles[$job->getId()]);

        return true;
    }

    public function markAsFailed(JobEntity $job, string $error, string $queue = 'default'): bool
    {
        $job->setStatus('failed');
        $job->setError($error);

        $entry = $this->receiptHandles[$job->getId()] ?? null;
        $targetQueue = ($entry !== null && $queue === 'default') ? $entry['queue'] : $queue;

        if ($this->config->deadLetterQueueSuffix !== null) {
            $dlqQueue = $this->appendQueueSuffix($targetQueue, $this->config->deadLetterQueueSuffix);
            $dlqPayload = $job->toArray();
            $dlqPayload['failedAt'] = gmdate('c', $this->clock->now());
            $dlqPayload['originalQueue'] = $targetQueue;

            $this->callSqs('SendMessage', [
                'QueueUrl' => $this->config->queueUrl($dlqQueue),
                'MessageBody' => $this->encodeJson($dlqPayload, 'SendMessage'),
                'DelaySeconds' => 0,
            ]);
        }

        if ($entry !== null) {
            $this->callSqs('DeleteMessage', [
                'QueueUrl' => $entry['queueUrl'],
                'ReceiptHandle' => $entry['receiptHandle'],
            ]);

            unset($this->receiptHandles[$job->getId()]);
        }

        return true;
    }

    public function retry(JobEntity $job, string $queue = 'default', int $attempts = 0): bool
    {
        if ($attempts > 0) {
            $job->setAttempts($attempts);
        } else {
            $job->incrementAttempts();
        }

        $job->setStatus('pending');

        $delaySeconds = $this->calculateRetryDelay($job->getAttempts());

        $this->callSqs('SendMessage', [
            'QueueUrl' => $this->config->queueUrl($queue),
            'MessageBody' => $job->toJson(),
            'DelaySeconds' => $delaySeconds,
        ]);

        $entry = $this->receiptHandles[$job->getId()] ?? null;
        if ($entry !== null) {
            $this->callSqs('DeleteMessage', [
                'QueueUrl' => $entry['queueUrl'],
                'ReceiptHandle' => $entry['receiptHandle'],
            ]);

            unset($this->receiptHandles[$job->getId()]);
        }

        return true;
    }

    public function lock(string $jobId, int $ttl = 60): bool
    {
        $entry = $this->receiptHandles[$jobId] ?? null;
        if ($entry !== null) {
            $this->callSqs('ChangeMessageVisibility', [
                'QueueUrl' => $entry['queueUrl'],
                'ReceiptHandle' => $entry['receiptHandle'],
                'VisibilityTimeout' => max(0, min(self::MAX_SQS_VISIBILITY_TIMEOUT, $ttl)),
            ]);

            return true;
        }

        $now = $this->clock->now();
        if (isset($this->localLocks[$jobId]) && $this->localLocks[$jobId] > $now) {
            return false;
        }

        $this->localLocks[$jobId] = $now + max(0, $ttl);

        return true;
    }

    public function unlock(string $jobId): bool
    {
        $entry = $this->receiptHandles[$jobId] ?? null;
        if ($entry !== null) {
            $this->callSqs('ChangeMessageVisibility', [
                'QueueUrl' => $entry['queueUrl'],
                'ReceiptHandle' => $entry['receiptHandle'],
                'VisibilityTimeout' => 0,
            ]);
        }

        unset($this->localLocks[$jobId]);

        return true;
    }

    public function size(string $queue = 'default'): int
    {
        $response = $this->callSqs('GetQueueAttributes', [
            'QueueUrl' => $this->config->queueUrl($queue),
            'AttributeNames' => ['ApproximateNumberOfMessages'],
        ]);

        $attributes = $response['Attributes'] ?? null;
        if (!is_array($attributes)) {
            return 0;
        }

        $count = $attributes['ApproximateNumberOfMessages'] ?? 0;

        return is_numeric($count) ? (int) $count : 0;
    }

    public function clear(string $queue = 'default'): int
    {
        $queueUrl = $this->config->queueUrl($queue);
        $count = $this->size($queue);

        $this->callSqs('PurgeQueue', [
            'QueueUrl' => $queueUrl,
        ]);

        foreach ($this->receiptHandles as $jobId => $entry) {
            if ($entry['queueUrl'] === $queueUrl) {
                unset($this->receiptHandles[$jobId], $this->localLocks[$jobId]);
            }
        }

        return $count;
    }

    /**
     * @return list<JobEntity>
     */
    public function getJobs(string $queue = 'default', int $limit = 10): array
    {
        return [];
    }

    /**
     * @return list<JobEntity>
     */
    public function getDueJobs(string $queue = 'default'): array
    {
        return [];
    }

    public function migrateScheduledJobs(string $queue = 'default'): int
    {
        return 0;
    }

    public function receiptHandleFor(string $jobId): ?string
    {
        return $this->receiptHandles[$jobId]['receiptHandle'] ?? null;
    }

    private function calculateRetryDelay(int $attempts): int
    {
        $base = $this->config->baseRetryDelaySeconds;
        $cap = min(self::MAX_SQS_DELAY_SECONDS, $this->config->maxRetryDelaySeconds);

        if ($base <= 0 || $cap <= 0) {
            return 0;
        }

        $exponent = min(30, max(0, $attempts - 1));
        $delay = $base * (1 << $exponent);

        return min($cap, $delay);
    }

    private function appendQueueSuffix(string $queue, string $suffix): string
    {
        if (str_starts_with($queue, 'https://') || str_starts_with($queue, 'http://')) {
            return rtrim($queue, '/') . $suffix;
        }

        return $queue . $suffix;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function callSqs(string $action, array $payload): array
    {
        $url = $this->config->endpointUrl();
        $target = 'AmazonSQS.' . $action;
        $json = $this->encodeJson($payload, $action);
        $request = $this->signer->signRequest($url, $target, $json);

        try {
            $response = $this->httpClient->sendRequest($request);
        } catch (Throwable $e) {
            if ($e instanceof SqsException) {
                throw $e;
            }

            throw new SqsException(
                sprintf('SQS %s transport request failed: %s', $action, $e->getMessage()),
                null,
                0,
                '',
                $e,
            );
        }

        $status = $response->getStatusCode();
        $body = (string) $response->getBody();

        if ($status < 200 || $status >= 300) {
            $headerErrorType = $response->getHeaderLine('X-Amzn-Errortype');

            throw SqsException::fromHttpResponse(
                $action,
                $status,
                $body,
                $headerErrorType !== '' ? $headerErrorType : null,
            );
        }

        if (trim($body) === '') {
            return [];
        }

        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new SqsException(
                sprintf('SQS %s returned invalid JSON: %s', $action, $e->getMessage()),
                null,
                $status,
                $body,
                $e,
            );
        }

        if (!is_array($decoded)) {
            throw new SqsException(
                sprintf('SQS %s returned an unexpected JSON root type.', $action),
                null,
                $status,
                $body,
            );
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function encodeJson(array $payload, string $action): string
    {
        try {
            return json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new SqsException(
                sprintf('SQS %s payload encoding failed: %s', $action, $e->getMessage()),
                null,
                0,
                '',
                $e,
            );
        }
    }
}
