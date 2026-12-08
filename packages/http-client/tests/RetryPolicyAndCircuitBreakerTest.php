<?php
declare(strict_types=1);

namespace NeoFramework\HttpClient\Tests;

use InvalidArgumentException;
use NeoFramework\Core\Testing\FakeClock;
use NeoFramework\HttpClient\CircuitBreaker;
use NeoFramework\HttpClient\CircuitState;
use NeoFramework\HttpClient\Exceptions\CircuitOpenException;
use NeoFramework\HttpClient\Exceptions\HttpRequestException;
use NeoFramework\HttpClient\HttpClient;
use NeoFramework\HttpClient\RetryPolicy;
use NeoFramework\HttpClient\Testing\FakeHttpClient;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class RetryPolicyAndCircuitBreakerTest extends TestCase
{
    public function testRetryPolicyValidatesConstructorArguments(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new RetryPolicy(maxAttempts: 0);
    }

    public function testRetryPolicyComputesExponentialBackoffAndRespectsRetryAfter(): void
    {
        $policy = new RetryPolicy(
            maxAttempts: 4,
            baseDelayMs: 100,
            multiplier: 2.0,
            maxDelayMs: 500,
            jitter: false,
        );

        self::assertSame(100, $policy->delayForAttempt(1));
        self::assertSame(200, $policy->delayForAttempt(2));
        self::assertSame(400, $policy->delayForAttempt(3));
        self::assertSame(500, $policy->delayForAttempt(4));

        $retryAfterResponse = FakeHttpClient::response('', 429, ['Retry-After' => '0.3']);
        self::assertSame(300, $policy->delayForAttempt(1, $retryAfterResponse));

        $cappedRetryAfter = FakeHttpClient::response('', 503, ['Retry-After' => '10']);
        self::assertSame(500, $policy->delayForAttempt(1, $cappedRetryAfter));

        $jitterPolicy = new RetryPolicy(
            maxAttempts: 3,
            baseDelayMs: 200,
            multiplier: 2.0,
            maxDelayMs: 400,
            jitter: true,
        );
        $jittered = $jitterPolicy->delayForAttempt(1);
        self::assertGreaterThanOrEqual(100, $jittered);
        self::assertLessThanOrEqual(200, $jittered);
    }

    public function testHttpClientRetriesTransientFailuresAndRewindsRequestBody(): void
    {
        $sleeps = [];
        $fake = (new FakeHttpClient())->sequence([
            FakeHttpClient::response('busy', 503, ['Retry-After' => '0.15']),
            new RuntimeException('temporary connection reset'),
            FakeHttpClient::json(['created' => true], 201),
        ]);

        $policy = new RetryPolicy(
            maxAttempts: 3,
            baseDelayMs: 50,
            multiplier: 2.0,
            maxDelayMs: 1000,
            jitter: false,
            sleeper: static function (int $ms) use (&$sleeps): void {
                $sleeps[] = $ms;
            },
        );

        $client = (new HttpClient($fake))->withRetry($policy);
        $response = $client->post('https://api.example.com/jobs', ['task' => 'sync']);

        self::assertSame(201, $response->status());
        self::assertSame(['created' => true], $response->json());
        self::assertSame([150, 100], $sleeps);

        $fake->assertSentCount(3);
        foreach ($fake->recorded() as $entry) {
            self::assertSame('{"task":"sync"}', (string) $entry['request']->getBody());
        }
    }

    public function testHttpClientThrowsAfterExhaustingRetryAttemptsOnExceptions(): void
    {
        $sleeps = [];
        $fake = (new FakeHttpClient())->sequence([
            new RuntimeException('attempt 1 failed'),
            new RuntimeException('attempt 2 failed'),
        ]);

        $policy = new RetryPolicy(
            maxAttempts: 2,
            baseDelayMs: 25,
            multiplier: 2.0,
            maxDelayMs: 100,
            jitter: false,
            sleeper: static function (int $ms) use (&$sleeps): void {
                $sleeps[] = $ms;
            },
        );

        $client = (new HttpClient($fake))->withRetry($policy);

        try {
            $client->get('https://api.example.com/flaky');
            self::fail('Expected HttpRequestException.');
        } catch (HttpRequestException $exception) {
            self::assertSame('attempt 2 failed', $exception->getMessage());
            self::assertNull($exception->response);
            self::assertInstanceOf(RuntimeException::class, $exception->getPrevious());
        }

        self::assertSame([25], $sleeps);
        $fake->assertSentCount(2);
    }

    public function testHttpClientDoesNotRetryExceptionsWhenDisabled(): void
    {
        $fake = (new FakeHttpClient())->sequence([
            new RuntimeException('boom'),
            FakeHttpClient::response('recovered', 200),
        ]);

        $policy = new RetryPolicy(
            maxAttempts: 3,
            baseDelayMs: 10,
            jitter: false,
            retryOnExceptions: false,
        );

        $client = (new HttpClient($fake))->withRetry($policy);

        $this->expectException(HttpRequestException::class);
        try {
            $client->get('https://api.example.com/fail-fast');
        } finally {
            $fake->assertSentCount(1);
        }
    }

    public function testCircuitBreakerTransitionsThroughClosedOpenHalfOpenAndClosed(): void
    {
        $clock = new FakeClock(1_000);
        $breaker = new CircuitBreaker(
            failureThreshold: 2,
            cooldownSeconds: 30,
            windowSeconds: 60,
            clock: $clock,
        );

        $fake = (new FakeHttpClient())->sequence([
            FakeHttpClient::response('err 1', 500),
            FakeHttpClient::response('err 2', 503),
            FakeHttpClient::response('probe failed', 500),
            FakeHttpClient::response('probe ok', 200),
            FakeHttpClient::response('after recovery', 200),
        ]);

        $client = (new HttpClient($fake))->withCircuitBreaker($breaker);

        self::assertSame(CircuitState::Closed, $breaker->state('api.example.com'));

        $client->get('https://api.example.com/orders');
        self::assertSame(CircuitState::Closed, $breaker->state('api.example.com'));

        $client->get('https://api.example.com/orders');
        self::assertSame(CircuitState::Open, $breaker->state('api.example.com'));

        try {
            $client->get('https://api.example.com/orders');
            self::fail('Expected CircuitOpenException while circuit is open.');
        } catch (CircuitOpenException $exception) {
            self::assertSame('api.example.com', $exception->service);
        }

        // Transport não deve ser chamado enquanto o circuito estiver aberto.
        $fake->assertSentCount(2);

        // Avança o relógio pelo cooldown -> HalfOpen.
        $clock->advance(30);
        self::assertSame(CircuitState::HalfOpen, $breaker->state('api.example.com'));

        // Falha no probe reabre o circuito por um novo cooldown completo.
        $client->get('https://api.example.com/orders');
        self::assertSame(CircuitState::Open, $breaker->state('api.example.com'));

        $clock->advance(29);
        self::assertSame(CircuitState::Open, $breaker->state('api.example.com'));

        $clock->advance(1);
        self::assertSame(CircuitState::HalfOpen, $breaker->state('api.example.com'));

        // Sucesso no probe fecha o circuito novamente.
        $probeResponse = $client->get('https://api.example.com/orders');
        self::assertTrue($probeResponse->ok());
        self::assertSame(CircuitState::Closed, $breaker->state('api.example.com'));

        $nextResponse = $client->get('https://api.example.com/orders');
        self::assertSame('after recovery', $nextResponse->body());
        $fake->assertSentCount(5);
    }

    public function testCircuitBreakerPersistsStateAcrossInstancesUsingCachePool(): void
    {
        $clock = new FakeClock(0);
        $cache = new ArrayAdapter();

        $breakerA = new CircuitBreaker(
            failureThreshold: 2,
            cooldownSeconds: 20,
            windowSeconds: 60,
            clock: $clock,
            cache: $cache,
        );
        $breakerB = new CircuitBreaker(
            failureThreshold: 2,
            cooldownSeconds: 20,
            windowSeconds: 60,
            clock: $clock,
            cache: $cache,
        );

        $breakerA->recordFailure('billing:8443');
        $breakerB->recordFailure('billing:8443');

        self::assertSame(CircuitState::Open, $breakerA->state('billing:8443'));
        self::assertSame(CircuitState::Open, $breakerB->state('billing:8443'));
        self::assertFalse($breakerB->allowRequest('billing:8443'));

        $clock->advance(20);
        self::assertSame(CircuitState::HalfOpen, $breakerB->state('billing:8443'));
        self::assertTrue($breakerB->allowRequest('billing:8443'));
        // Apenas uma sonda concorrente permitida enquanto half-open.
        self::assertFalse($breakerA->allowRequest('billing:8443'));

        $breakerA->recordSuccess('billing:8443');
        self::assertSame(CircuitState::Closed, $breakerB->state('billing:8443'));
    }

    public function testCircuitBreakerPrunesExpiredWindowFailuresAndIgnores4xx(): void
    {
        $clock = new FakeClock(100);
        $breaker = new CircuitBreaker(
            failureThreshold: 2,
            cooldownSeconds: 30,
            windowSeconds: 10,
            clock: $clock,
        );

        $breaker->recordFailure('search');
        $clock->advance(11);
        $breaker->recordFailure('search');
        self::assertSame(CircuitState::Closed, $breaker->state('search'));

        $fake = new FakeHttpClient([
            'https://search.example.com/*' => FakeHttpClient::response('not found', 404),
        ]);
        $client = (new HttpClient($fake))->withCircuitBreaker($breaker, 'search');

        $client->get('https://search.example.com/1');
        $client->get('https://search.example.com/2');
        self::assertSame(CircuitState::Closed, $breaker->state('search'));
    }
}
