<?php
declare(strict_types=1);

namespace NeoFramework\Webhooks\Tests;

use GuzzleHttp\Psr7\Response as Psr7Response;
use GuzzleHttp\Psr7\ServerRequest;
use InvalidArgumentException;
use NeoFramework\Core\Testing\FakeClock;
use NeoFramework\Core\Testing\FakeDispatcher;
use NeoFramework\Webhooks\Events\WebhookDeliveryFailed;
use NeoFramework\Webhooks\Events\WebhookDispatched;
use NeoFramework\Webhooks\Exceptions\WebhookException;
use NeoFramework\Webhooks\Incoming\HmacSignatureVerifier;
use NeoFramework\Webhooks\Incoming\InMemoryReplayGuard;
use NeoFramework\Webhooks\Incoming\WebhookReceiver;
use NeoFramework\Webhooks\Outgoing\InMemoryDeliveryStore;
use NeoFramework\Webhooks\Outgoing\PdoDeliveryStore;
use NeoFramework\Webhooks\Outgoing\WebhookDelivery;
use NeoFramework\Webhooks\Outgoing\WebhookDispatcher;
use NeoFramework\Webhooks\Outgoing\WebhookSigner;
use NeoFramework\Webhooks\Outgoing\WebhookSubscription;
use NeoFramework\Webhooks\Testing\FakeWebhookDispatcher;
use PDO;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

final class OutgoingWebhookTest extends TestCase
{
    public function testWebhookSignerRoundTripWithGenericVerifierAndReceiver(): void
    {
        $clock = new FakeClock(1_700_000_500);
        $signer = new WebhookSigner(clock: $clock);
        $secret = 'whsec_roundtrip_key';
        $rawBody = '{"order_id":42,"status":"paid"}';

        $headers = $signer->sign($rawBody, $secret, 'del_roundtrip');

        self::assertSame('del_roundtrip', $headers['X-Webhook-Id']);
        self::assertSame('1700000500', $headers['X-Webhook-Timestamp']);
        self::assertStringStartsWith('t=1700000500,v1=', $headers['X-Webhook-Signature']);

        $request = new ServerRequest('POST', 'https://receiver.test/webhooks', array_merge($headers, [
            'X-Webhook-Event' => 'order.paid',
        ]), $rawBody);

        $verifier = HmacSignatureVerifier::generic(clock: $clock);
        $verifier->verify($request, $rawBody, $secret);

        $receiver = new WebhookReceiver(
            verifier: $verifier,
            replayGuard: new InMemoryReplayGuard($clock),
            clock: $clock,
        );
        $incoming = $receiver->receive($request, $secret);

        self::assertSame('del_roundtrip', $incoming->id);
        self::assertSame('order.paid', $incoming->event);
        self::assertSame(['order_id' => 42, 'status' => 'paid'], $incoming->payload);
    }

    public function testWebhookDispatcherRetries500ThenSucceedsAndRecordsEveryAttempt(): void
    {
        $clock = new FakeClock(1_700_001_000);
        $store = new InMemoryDeliveryStore();
        $events = new FakeDispatcher();
        $sleeps = [];
        $sentRequests = [];

        $http = $this->httpStub([
            new Psr7Response(500, [], 'temporary failure'),
            new Psr7Response(200, [], '{"received":true}'),
        ], $sentRequests);

        $dispatcher = new WebhookDispatcher(
            httpClient: $http,
            store: $store,
            dispatcher: $events,
            signer: new WebhookSigner(clock: $clock),
            clock: $clock,
            maxAttempts: 3,
            baseDelayMs: 100,
            multiplier: 2.0,
            maxDelayMs: 5_000,
            sleeper: static function (int $ms) use (&$sleeps): void {
                $sleeps[] = $ms;
            },
        );

        $subscription = new WebhookSubscription(
            id: 'sub_1',
            url: 'https://client.test/webhook',
            secret: 'sub_secret',
            events: ['order.*'],
            headers: ['X-Custom-Header' => 'abc'],
        );

        $delivery = $dispatcher->dispatch($subscription, 'order.completed', ['id' => 99]);

        self::assertTrue($delivery->succeeded);
        self::assertSame(2, $delivery->attempt);
        self::assertSame(200, $delivery->statusCode);
        self::assertSame('{"received":true}', $delivery->responseBody);
        self::assertNull($delivery->error);
        self::assertSame([100], $sleeps);
        self::assertCount(2, $sentRequests);

        // Verify signed outgoing request validates with HmacSignatureVerifier::generic().
        $outgoingRequest = $sentRequests[1];
        self::assertSame('abc', $outgoingRequest->getHeaderLine('X-Custom-Header'));
        self::assertSame('order.completed', $outgoingRequest->getHeaderLine('X-Webhook-Event'));
        self::assertSame($sentRequests[0]->getHeaderLine('X-Webhook-Id'), $outgoingRequest->getHeaderLine('X-Webhook-Id'));

        $serverRequest = new ServerRequest(
            'POST',
            $outgoingRequest->getUri(),
            $outgoingRequest->getHeaders(),
            (string) $outgoingRequest->getBody(),
        );
        HmacSignatureVerifier::generic(clock: $clock)->verify($serverRequest, (string) $outgoingRequest->getBody(), 'sub_secret');

        $recorded = $store->forSubscription('sub_1');
        self::assertCount(2, $recorded);
        self::assertSame(2, $recorded[0]->attempt);
        self::assertTrue($recorded[0]->succeeded);
        self::assertSame(1, $recorded[1]->attempt);
        self::assertFalse($recorded[1]->succeeded);
        self::assertSame(500, $recorded[1]->statusCode);

        $events->assertDispatched(WebhookDispatched::class);
        $events->assertNotDispatched(WebhookDeliveryFailed::class);
    }

    public function testWebhookDispatcherRecordsPermanentFailureAfterExhaustingRetriesAndHandlesExceptions(): void
    {
        $clock = new FakeClock(1_700_002_000);
        $store = new InMemoryDeliveryStore();
        $events = new FakeDispatcher();
        $sleeps = [];
        $requests = [];

        $transportException = new class ('Connection timed out') extends RuntimeException implements ClientExceptionInterface {
        };

        $http = $this->httpStub([
            $transportException,
            new Psr7Response(502, [], 'bad gateway'),
            new Psr7Response(503, [], 'service unavailable'),
        ], $requests);

        $dispatcher = new WebhookDispatcher(
            httpClient: $http,
            store: $store,
            dispatcher: $events,
            clock: $clock,
            maxAttempts: 3,
            baseDelayMs: 50,
            multiplier: 2.0,
            maxDelayMs: 1_000,
            sleeper: static function (int $ms) use (&$sleeps): void {
                $sleeps[] = $ms;
            },
        );

        $subscription = new WebhookSubscription('sub_fail', 'https://client.test/fail', 'sec');
        $result = $dispatcher->dispatch($subscription, 'invoice.failed', ['id' => 'inv_1']);

        self::assertFalse($result->succeeded);
        self::assertSame(3, $result->attempt);
        self::assertSame(503, $result->statusCode);
        self::assertSame('HTTP status 503', $result->error);
        self::assertSame([50, 100], $sleeps);

        $recorded = $store->forSubscription('sub_fail');
        self::assertCount(3, $recorded);
        self::assertSame(3, $recorded[0]->attempt);
        self::assertSame(2, $recorded[1]->attempt);
        self::assertSame(1, $recorded[2]->attempt);
        self::assertNull($recorded[2]->statusCode);
        self::assertSame('Connection timed out', $recorded[2]->error);

        $events->assertDispatched(WebhookDeliveryFailed::class);
        $events->assertNotDispatched(WebhookDispatched::class);
    }

    public function testWebhookDispatcherDoesNotRetryNonRetryable4xxOrInactiveSubscription(): void
    {
        $requests = [];
        $sleeps = [];
        $http = $this->httpStub([new Psr7Response(404, [], 'not found')], $requests);

        $dispatcher = new WebhookDispatcher(
            httpClient: $http,
            maxAttempts: 3,
            sleeper: static function (int $ms) use (&$sleeps): void {
                $sleeps[] = $ms;
            },
        );

        $sub = new WebhookSubscription('sub_404', 'https://client.test/missing', 'sec', events: ['user.deleted']);
        $delivery = $dispatcher->dispatch($sub, 'user.deleted', ['id' => 1]);

        self::assertFalse($delivery->succeeded);
        self::assertSame(1, $delivery->attempt);
        self::assertSame(404, $delivery->statusCode);
        self::assertSame([], $sleeps);
        self::assertCount(1, $requests);

        $inactive = new WebhookSubscription('sub_off', 'https://client.test/off', 'sec', active: false);
        $this->expectException(WebhookException::class);
        $dispatcher->dispatch($inactive, 'user.deleted', ['id' => 1]);
    }

    public function testPdoDeliveryStoreSqliteMemorySchemaAndNewestFirstOrdering(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $store = new PdoDeliveryStore($pdo);
        $store->ensureSchema();
        $store->ensureSchema();

        $store->record(new WebhookDelivery('d1', 'sub_a', 'order.created', 'https://a.test', 1, 500, 'err', false, 'HTTP status 500', 1_000));
        $store->record(new WebhookDelivery('d1', 'sub_a', 'order.created', 'https://a.test', 2, 200, 'ok', true, null, 1_000));
        $store->record(new WebhookDelivery('d2', 'sub_a', 'order.shipped', 'https://a.test', 1, null, null, false, 'timeout', 1_050));
        $store->record(new WebhookDelivery('d3', 'sub_b', 'order.created', 'https://b.test', 1, 202, 'accepted', true, null, 2_000));

        $subAAll = $store->forSubscription('sub_a');
        self::assertCount(3, $subAAll);
        self::assertSame('d2', $subAAll[0]->id);
        self::assertFalse($subAAll[0]->succeeded);
        self::assertNull($subAAll[0]->statusCode);
        self::assertNull($subAAll[0]->responseBody);
        self::assertSame('timeout', $subAAll[0]->error);

        // Same deliveredAt timestamp: attempt 2 inserted later appears before attempt 1.
        self::assertSame('d1', $subAAll[1]->id);
        self::assertSame(2, $subAAll[1]->attempt);
        self::assertTrue($subAAll[1]->succeeded);
        self::assertSame(200, $subAAll[1]->statusCode);
        self::assertNull($subAAll[1]->error);

        self::assertSame('d1', $subAAll[2]->id);
        self::assertSame(1, $subAAll[2]->attempt);
        self::assertFalse($subAAll[2]->succeeded);

        $subALimited = $store->forSubscription('sub_a', 2);
        self::assertCount(2, $subALimited);
        self::assertSame('d2', $subALimited[0]->id);
        self::assertSame(2, $subALimited[1]->attempt);

        $subB = $store->forSubscription('sub_b');
        self::assertCount(1, $subB);
        self::assertSame('d3', $subB[0]->id);

        // Verify portable DDL generation for all supported drivers.
        self::assertStringContainsString('BIGSERIAL', PdoDeliveryStore::schemaStatements('pgsql')[0]);
        self::assertStringContainsString('AUTO_INCREMENT', PdoDeliveryStore::schemaStatements('mysql')[0]);
        self::assertStringContainsString('AUTOINCREMENT', PdoDeliveryStore::schemaStatements('sqlite')[0]);

        $this->expectException(InvalidArgumentException::class);
        PdoDeliveryStore::schemaStatements('sqlsrv');
    }

    public function testFakeWebhookDispatcherAssertionsAndDeliveries(): void
    {
        $clock = new FakeClock(1_700_005_000);
        $fake = new FakeWebhookDispatcher($clock);
        $fake->assertNothingDispatched();

        $sub1 = new WebhookSubscription('sub_1', 'https://one.test/hook', 'secret_1');
        $sub2 = new WebhookSubscription('sub_2', 'https://two.test/hook', 'secret_2');

        $fake->dispatch($sub1, 'order.paid', ['amount' => 1500]);
        $fake->dispatch($sub2, 'order.paid', ['amount' => 3000]);
        $fake->dispatch($sub1, 'order.shipped', ['tracking' => 'TRK-9']);

        $fake->assertDispatched('order.paid');
        $fake->assertDispatched('order.paid', static fn (array $payload): bool => $payload['amount'] === 3000);
        $fake->assertDispatchedTo('sub_1', 'order.paid');
        $fake->assertDispatchedTo('https://two.test/hook', 'order.paid');
        $fake->assertDispatchedTo($sub1, 'order.shipped', static fn (array $payload): bool => $payload['tracking'] === 'TRK-9');
        $fake->assertDispatchedTimes('order.paid', 2);
        $fake->assertDispatchedTimes('order.shipped', 1);
        $fake->assertNotDispatched('order.refunded');

        $deliveries = $fake->deliveries();
        self::assertCount(3, $deliveries);
        self::assertSame('sub_1', $deliveries[0]->subscriptionId);
        self::assertSame(1_700_005_000, $deliveries[0]->deliveredAt);

        $failedAssertion = false;
        try {
            $fake->assertNothingDispatched();
        } catch (AssertionFailedError) {
            $failedAssertion = true;
        }
        self::assertTrue($failedAssertion);
    }

    /**
     * @param list<ResponseInterface|Throwable> $sequence
     * @param list<RequestInterface> $recorded
     */
    private function httpStub(array $sequence, array &$recorded): ClientInterface
    {
        return new class ($sequence, $recorded) implements ClientInterface {
            /** @var list<ResponseInterface|Throwable> */
            private array $queue;

            /**
             * @param list<ResponseInterface|Throwable> $sequence
             * @param list<RequestInterface> $recorded
             */
            public function __construct(
                array $sequence,
                private array &$recorded,
            ) {
                $this->queue = $sequence;
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->recorded[] = $request;
                $next = array_shift($this->queue);

                if ($next instanceof Throwable) {
                    throw $next;
                }

                if ($next instanceof ResponseInterface) {
                    return $next;
                }

                return new Psr7Response(200);
            }
        };
    }
}
