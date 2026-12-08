<?php
declare(strict_types=1);

namespace NeoFramework\Webhooks\Tests;

use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Utils;
use NeoFramework\Core\Jobs\Entity\JobEntity;
use NeoFramework\Core\Jobs\JobProcessor;
use NeoFramework\Core\Request;
use NeoFramework\Core\Response;
use NeoFramework\Core\Testing\FakeClock;
use NeoFramework\Core\Testing\FakeDispatcher;
use NeoFramework\Core\Testing\FakeQueue;
use NeoFramework\Webhooks\Events\WebhookReceived;
use NeoFramework\Webhooks\Exceptions\InvalidSignatureException;
use NeoFramework\Webhooks\Exceptions\ReplayDetectedException;
use NeoFramework\Webhooks\Exceptions\WebhookException;
use NeoFramework\Webhooks\Incoming\CacheReplayGuard;
use NeoFramework\Webhooks\Incoming\HmacSignatureVerifier;
use NeoFramework\Webhooks\Incoming\IncomingWebhook;
use NeoFramework\Webhooks\Incoming\InMemoryReplayGuard;
use NeoFramework\Webhooks\Incoming\WebhookReceiver;
use NeoFramework\Webhooks\Jobs\ProcessWebhookJob;
use NeoFramework\Webhooks\Middleware\WebhookMiddleware;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class IncomingWebhookTest extends TestCase
{
    protected function tearDown(): void
    {
        ProcessWebhookJob::reset();
    }

    public function testGenericVerifierAcceptsValidAndRejectsTamperedOrExpired(): void
    {
        $clock = new FakeClock(1_700_000_000);
        $verifier = HmacSignatureVerifier::generic(toleranceSeconds: 300, clock: $clock);
        $secret = 'whsec_generic_test';
        $body = '{"event":"order.paid","id":"del_1"}';
        $sig = hash_hmac('sha256', '1700000000.' . $body, $secret);

        $validRequest = new Request('POST', '/webhooks', [
            'X-Webhook-Signature' => 't=1700000000,v1=' . $sig,
        ], $body);

        $verifier->verify($validRequest, $body, $secret);
        $this->addToAssertionCount(1);

        try {
            $verifier->verify($validRequest, '{"event":"order.paid","id":"tampered"}', $secret);
            self::fail('Expected InvalidSignatureException for tampered body.');
        } catch (InvalidSignatureException $exception) {
            self::assertStringContainsString('Invalid webhook signature', $exception->getMessage());
        }

        $clock->advance(301);

        $this->expectException(InvalidSignatureException::class);
        $verifier->verify($validRequest, $body, $secret);
    }

    public function testGithubVerifierAcceptsValidAndRejectsTampered(): void
    {
        $verifier = HmacSignatureVerifier::github();
        $secret = 'github_secret';
        $body = '{"action":"opened","number":7}';
        $sig = 'sha256=' . hash_hmac('sha256', $body, $secret);

        $request = new Request('POST', '/webhooks/github', [
            'X-Hub-Signature-256' => $sig,
            'X-GitHub-Delivery' => 'gh-del-1',
            'X-GitHub-Event' => 'pull_request',
        ], $body);

        $verifier->verify($request, $body, $secret);
        $this->addToAssertionCount(1);

        $this->expectException(InvalidSignatureException::class);
        $verifier->verify($request, '{"action":"closed","number":7}', $secret);
    }

    public function testStripeVerifierSupportsKeyRotationAndEnforcesToleranceWithFakeClock(): void
    {
        $clock = new FakeClock(1_700_000_100);
        $verifier = HmacSignatureVerifier::stripe(toleranceSeconds: 60, clock: $clock);
        $secret = 'whsec_stripe_live';
        $body = '{"id":"evt_123","type":"invoice.payment_succeeded"}';
        $validSig = hash_hmac('sha256', '1700000080.' . $body, $secret);
        $rotatedOutSig = hash_hmac('sha256', '1700000080.' . $body, 'old_secret');

        $request = new Request('POST', '/webhooks/stripe', [
            'Stripe-Signature' => sprintf('t=1700000080,v1=%s,v1=%s', $rotatedOutSig, $validSig),
        ], $body);

        $verifier->verify($request, $body, $secret);
        $this->addToAssertionCount(1);

        // Advance past 60 seconds from t=1700000080 (1700000100 + 41 = 1700000141, diff 61s).
        $clock->advance(41);

        $this->expectException(InvalidSignatureException::class);
        $verifier->verify($request, $body, $secret);
    }

    /** @return array<string, array{string, string, int}> */
    public static function invalidSignatureHeaderProvider(): array
    {
        return [
            'missing header' => ['', '1700000000', 1_700_000_000],
            'missing v1' => ['t=1700000000', '1700000000', 1_700_000_000],
            'non-numeric t' => ['t=notanumber,v1=abc', '1700000000', 1_700_000_000],
            'future timestamp outside window' => ['t=1700000500,v1=ignored', '1700000500', 1_700_000_000],
        ];
    }

    #[DataProvider('invalidSignatureHeaderProvider')]
    public function testVerifierRejectsMalformedOrOutOfWindowHeaders(string $headerValue, string $ts, int $now): void
    {
        $clock = new FakeClock($now);
        $verifier = HmacSignatureVerifier::stripe(toleranceSeconds: 300, clock: $clock);
        $body = '{"id":"evt_1"}';
        $secret = 'secret';

        if ($headerValue === 't=1700000500,v1=ignored') {
            $headerValue = 't=' . $ts . ',v1=' . hash_hmac('sha256', $ts . '.' . $body, $secret);
        }

        $headers = $headerValue !== '' ? ['Stripe-Signature' => $headerValue] : [];
        $request = new Request('POST', '/webhooks/stripe', $headers, $body);

        $this->expectException(InvalidSignatureException::class);
        $verifier->verify($request, $body, $secret);
    }

    public function testCustomHexVerifierWithSha512AndTimestampHeader(): void
    {
        $clock = new FakeClock(2_000);
        $verifier = new HmacSignatureVerifier(
            header: 'X-Custom-Sig',
            format: HmacSignatureVerifier::FORMAT_HEX,
            algorithm: 'sha512',
            prefix: 'sha512=',
            toleranceSeconds: 120,
            clock: $clock,
            timestampHeader: 'X-Custom-Ts',
        );

        $secret = 'partner_secret';
        $body = '{"ok":true}';
        $sig = 'sha512=' . hash_hmac('sha512', '1950.' . $body, $secret);

        $request = new Request('POST', '/webhooks/partner', [
            'X-Custom-Sig' => $sig,
            'X-Custom-Ts' => '1950',
        ], $body);

        $verifier->verify($request, $body, $secret);
        $this->addToAssertionCount(1);
    }

    public function testInMemoryReplayGuardClaimsAndExpiresWithClock(): void
    {
        $clock = new FakeClock(1_000);
        $guard = new InMemoryReplayGuard($clock);

        self::assertTrue($guard->claim('delivery-1', 60));
        self::assertFalse($guard->claim('delivery-1', 60));
        self::assertTrue($guard->claim('delivery-2', 60));

        $clock->advance(59);
        self::assertFalse($guard->claim('delivery-1', 60));

        $clock->advance(1);
        self::assertTrue($guard->claim('delivery-1', 60));
    }

    public function testCacheReplayGuardWithSymfonyArrayAdapter(): void
    {
        $pool = new ArrayAdapter();
        $guard = new CacheReplayGuard($pool);

        self::assertTrue($guard->claim('evt/special:id-1', 300));
        self::assertFalse($guard->claim('evt/special:id-1', 300));
        self::assertTrue($guard->claim('evt/special:id-2', 300));
    }

    public function testWebhookReceiverDispatchesEventAndEnqueuesProcessWebhookJob(): void
    {
        $clock = new FakeClock(1_700_000_000);
        $dispatcher = new FakeDispatcher();
        $queue = new FakeQueue();
        $guard = new InMemoryReplayGuard($clock);

        $receiver = new WebhookReceiver(
            verifier: HmacSignatureVerifier::generic(clock: $clock),
            replayGuard: $guard,
            dispatcher: $dispatcher,
            queue: $queue,
            source: 'billing',
            queueName: 'webhooks',
            clock: $clock,
        );

        $secret = 'whsec_test';
        $body = '{"invoice":"inv_42","paid":true}';
        $sig = hash_hmac('sha256', '1700000000.' . $body, $secret);

        $request = new Request('POST', '/webhooks/billing', [
            'X-Webhook-Id' => 'del_abc',
            'X-Webhook-Event' => 'invoice.paid',
            'X-Webhook-Signature' => 't=1700000000,v1=' . $sig,
        ], $body);

        $webhook = $receiver->receive($request, $secret);

        self::assertSame('del_abc', $webhook->id);
        self::assertSame('billing', $webhook->source);
        self::assertSame('invoice.paid', $webhook->event);
        self::assertSame(['invoice' => 'inv_42', 'paid' => true], $webhook->payload);
        self::assertSame(1_700_000_000, $webhook->receivedAt);

        $dispatcher->assertDispatched(WebhookReceived::class, static function (WebhookReceived $event): bool {
            return $event->webhook->id === 'del_abc' && $event->webhook->event === 'invoice.paid';
        });

        $queue->assertPushed(ProcessWebhookJob::class, static function (JobEntity $job, string $queueName): bool {
            $args = $job->getArgs();

            return $queueName === 'webhooks'
                && isset($args['webhook'])
                && is_array($args['webhook'])
                && $args['webhook']['id'] === 'del_abc';
        });

        // Executing queued job triggers configured handler and dispatcher.
        $handledWebhook = null;
        $jobDispatcher = new FakeDispatcher();
        ProcessWebhookJob::setHandler(static function (IncomingWebhook $incoming) use (&$handledWebhook): void {
            $handledWebhook = $incoming;
        });
        ProcessWebhookJob::setDispatcher($jobDispatcher);

        $queuedJob = $queue->dequeue('webhooks');
        self::assertNotNull($queuedJob);
        $processor = new JobProcessor($queue);
        self::assertTrue($processor->processJob($queuedJob, 'webhooks'));
        self::assertInstanceOf(IncomingWebhook::class, $handledWebhook);
        self::assertSame('del_abc', $handledWebhook->id);
        $jobDispatcher->assertDispatched(WebhookReceived::class);

        // Replay must be rejected.
        $this->expectException(ReplayDetectedException::class);
        $receiver->receive($request, $secret);
    }

    public function testWebhookReceiverQueueOnlySkipsSynchronousEventDispatch(): void
    {
        $clock = new FakeClock(1_700_000_000);
        $dispatcher = new FakeDispatcher();
        $queue = new FakeQueue();

        $receiver = new WebhookReceiver(
            verifier: HmacSignatureVerifier::generic(clock: $clock),
            replayGuard: new InMemoryReplayGuard($clock),
            dispatcher: $dispatcher,
            queue: $queue,
            queueOnly: true,
            clock: $clock,
        );

        $secret = 'whsec_test';
        $body = '{"event":"user.created"}';
        $sig = hash_hmac('sha256', '1700000000.' . $body, $secret);

        $request = new Request('POST', '/webhooks', [
            'X-Webhook-Id' => 'del_q1',
            'X-Webhook-Signature' => 't=1700000000,v1=' . $sig,
        ], $body);

        $webhook = $receiver->receive($request, $secret);

        self::assertSame('user.created', $webhook->event);
        $dispatcher->assertNothingDispatched();
        $queue->assertPushedTimes(ProcessWebhookJob::class, 1);
    }

    public function testWebhookReceiverRejectsMalformedJsonWithWebhookException(): void
    {
        $clock = new FakeClock(1_700_000_000);
        $receiver = new WebhookReceiver(
            verifier: HmacSignatureVerifier::generic(clock: $clock),
            clock: $clock,
        );

        $secret = 'whsec_test';
        $malformed = '{invalid-json';
        $sig = hash_hmac('sha256', '1700000000.' . $malformed, $secret);

        $request = new Request('POST', '/webhooks', [
            'X-Webhook-Id' => 'del_bad',
            'X-Webhook-Signature' => 't=1700000000,v1=' . $sig,
        ], $malformed);

        $this->expectException(WebhookException::class);
        $receiver->receive($request, $secret);
    }

    public function testWebhookMiddlewareHandles401409200400AndPassThrough(): void
    {
        $clock = new FakeClock(1_700_000_000);
        $guard = new InMemoryReplayGuard($clock);
        $receiver = new WebhookReceiver(
            verifier: HmacSignatureVerifier::generic(clock: $clock),
            replayGuard: $guard,
            source: 'payments',
            clock: $clock,
        );

        $secret = 'whsec_mw';
        $handlerCalled = 0;
        $capturedWebhook = null;
        $capturedBodyAfterMiddleware = null;

        $handler = $this->handler(static function (ServerRequestInterface $request) use (
            &$handlerCalled,
            &$capturedWebhook,
            &$capturedBodyAfterMiddleware,
        ): ResponseInterface {
            $handlerCalled++;
            $capturedWebhook = $request->getAttribute(WebhookMiddleware::WEBHOOK_ATTRIBUTE);
            $capturedBodyAfterMiddleware = (string) $request->getBody();

            return Response::fromJson(['handled' => true], 200);
        });

        $middleware = new WebhookMiddleware($receiver, $secret, rejectReplaysWithConflict: true, passToHandler: true);

        // 1. Invalid signature -> 401
        $invalidReq = new Request('POST', '/webhooks', [
            'X-Webhook-Signature' => 't=1700000000,v1=wrong',
        ], '{"ok":true}');
        $res401 = $middleware->process($invalidReq, $handler);
        self::assertSame(401, $res401->getStatusCode());
        self::assertSame(0, $handlerCalled);

        // 2. Invalid JSON payload -> 400
        $badBody = '{not json';
        $badSig = hash_hmac('sha256', '1700000000.' . $badBody, $secret);
        $badReq = new Request('POST', '/webhooks', [
            'X-Webhook-Id' => 'bad_json',
            'X-Webhook-Signature' => 't=1700000000,v1=' . $badSig,
        ], $badBody);
        $res400 = $middleware->process($badReq, $handler);
        self::assertSame(400, $res400->getStatusCode());
        self::assertSame(0, $handlerCalled);

        // 3. Valid request (with non-seekable stream) -> attaches attribute & passes to handler
        $validBody = '{"charge":"ch_1"}';
        $validSig = hash_hmac('sha256', '1700000000.' . $validBody, $secret);
        $nonSeekStream = new NoSeekStream(Utils::streamFor($validBody));
        $validReq = new Request('POST', '/webhooks', [
            'X-Webhook-Id' => 'del_ok_1',
            'X-Webhook-Event' => 'charge.succeeded',
            'X-Webhook-Signature' => 't=1700000000,v1=' . $validSig,
        ], $nonSeekStream);

        $resOk = $middleware->process($validReq, $handler);
        self::assertSame(200, $resOk->getStatusCode());
        self::assertSame(1, $handlerCalled);
        self::assertInstanceOf(IncomingWebhook::class, $capturedWebhook);
        self::assertSame('del_ok_1', $capturedWebhook->id);
        self::assertSame($validBody, $capturedBodyAfterMiddleware);

        // 4. Replay with rejectReplaysWithConflict = true -> 409
        $replayReq = new Request('POST', '/webhooks', [
            'X-Webhook-Id' => 'del_ok_1',
            'X-Webhook-Event' => 'charge.succeeded',
            'X-Webhook-Signature' => 't=1700000000,v1=' . $validSig,
        ], $validBody);
        $res409 = $middleware->process($replayReq, $handler);
        self::assertSame(409, $res409->getStatusCode());
        self::assertSame(1, $handlerCalled);

        // 5. Replay with rejectReplaysWithConflict = false -> 200
        $idempotentMiddleware = new WebhookMiddleware($receiver, $secret, rejectReplaysWithConflict: false, passToHandler: true);
        $res200 = $idempotentMiddleware->process($replayReq, $handler);
        self::assertSame(200, $res200->getStatusCode());
        self::assertSame(1, $handlerCalled);
        $duplicateData = json_decode((string) $res200->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('duplicate', $duplicateData['status']);

        // 6. Direct 202 Accepted response when passToHandler = false
        $directMiddleware = new WebhookMiddleware($receiver, $secret, passToHandler: false);
        $directBody = '{"charge":"ch_2"}';
        $directSig = hash_hmac('sha256', '1700000000.' . $directBody, $secret);
        $directReq = new Request('POST', '/webhooks', [
            'X-Webhook-Id' => 'del_ok_2',
            'X-Webhook-Event' => 'charge.captured',
            'X-Webhook-Signature' => 't=1700000000,v1=' . $directSig,
        ], $directBody);

        $res202 = $directMiddleware->process($directReq, $handler);
        self::assertSame(202, $res202->getStatusCode());
        self::assertSame(1, $handlerCalled);
        $acceptedData = json_decode((string) $res202->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('accepted', $acceptedData['status']);
        self::assertSame('del_ok_2', $acceptedData['id']);
        self::assertSame('charge.captured', $acceptedData['event']);
    }

    /**
     * @param callable(ServerRequestInterface): ResponseInterface $fn
     */
    private function handler(callable $fn): RequestHandlerInterface
    {
        return new class ($fn) implements RequestHandlerInterface {
            /** @param callable(ServerRequestInterface): ResponseInterface $fn */
            public function __construct(private $fn)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return ($this->fn)($request);
            }
        };
    }
}
