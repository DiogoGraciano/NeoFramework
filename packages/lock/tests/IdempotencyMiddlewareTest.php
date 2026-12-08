<?php
declare(strict_types=1);

namespace NeoFramework\Lock\Tests;

use NeoFramework\Core\Request;
use NeoFramework\Core\Response;
use NeoFramework\Lock\LockManager;
use NeoFramework\Lock\Middleware\IdempotencyMiddleware;
use NeoFramework\Lock\Stores\InMemoryLockStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class IdempotencyMiddlewareTest extends TestCase
{
    public function testFirstPostExecutesOnceAndReplayReturnsCachedResponse(): void
    {
        $cache = new ArrayAdapter();
        $locks = new LockManager(new InMemoryLockStore());
        $middleware = new IdempotencyMiddleware($cache, $locks);

        $executions = 0;
        $handler = $this->handler(function (ServerRequestInterface $request) use (&$executions): ResponseInterface {
            $executions++;

            return Response::fromJson([
                'created' => $executions,
                'payload' => (string) $request->getBody(),
            ], 201)->withHeader('X-Order-Id', 'ord_123');
        });

        $first = $middleware->process(
            new Request('POST', '/orders', ['Idempotency-Key' => 'key-1'], '{"amount":500}'),
            $handler,
        );

        self::assertSame(1, $executions);
        self::assertSame(201, $first->getStatusCode());
        self::assertSame('', $first->getHeaderLine('Idempotency-Replayed'));
        self::assertSame('ord_123', $first->getHeaderLine('X-Order-Id'));
        self::assertSame('{"created":1,"payload":"{\"amount\":500}"}', (string) $first->getBody());

        $replay = $middleware->process(
            new Request('POST', '/orders', ['Idempotency-Key' => 'key-1'], '{"amount":500}'),
            $handler,
        );

        self::assertSame(1, $executions);
        self::assertSame(201, $replay->getStatusCode());
        self::assertSame('true', $replay->getHeaderLine('Idempotency-Replayed'));
        self::assertSame('ord_123', $replay->getHeaderLine('X-Order-Id'));
        self::assertSame('{"created":1,"payload":"{\"amount\":500}"}', (string) $replay->getBody());
    }

    public function testPayloadOrEndpointMismatchReturns409Conflict(): void
    {
        $cache = new ArrayAdapter();
        $locks = new LockManager(new InMemoryLockStore());
        $middleware = new IdempotencyMiddleware($cache, $locks);

        $executions = 0;
        $handler = $this->handler(function () use (&$executions): ResponseInterface {
            $executions++;

            return Response::fromJson(['ok' => true], 201);
        });

        $middleware->process(
            new Request('POST', '/orders', ['Idempotency-Key' => 'key-conflict'], '{"amount":100}'),
            $handler,
        );

        $differentBody = $middleware->process(
            new Request('POST', '/orders', ['Idempotency-Key' => 'key-conflict'], '{"amount":200}'),
            $handler,
        );
        self::assertSame(409, $differentBody->getStatusCode());
        self::assertSame('application/problem+json', $differentBody->getHeaderLine('Content-Type'));
        self::assertSame(1, $executions);

        $differentUri = $middleware->process(
            new Request('POST', '/payments', ['Idempotency-Key' => 'key-conflict'], '{"amount":100}'),
            $handler,
        );
        self::assertSame(409, $differentUri->getStatusCode());
        self::assertSame(1, $executions);
    }

    public function testInFlightLockedKeyReturns409Conflict(): void
    {
        $cache = new ArrayAdapter();
        $locks = new LockManager(new InMemoryLockStore());
        $middleware = new IdempotencyMiddleware($cache, $locks);

        $inFlight = $locks->lock('idempotency:' . hash('sha256', 'in-flight-key'), 30);
        self::assertTrue($inFlight->acquire());

        $executions = 0;
        $handler = $this->handler(function () use (&$executions): ResponseInterface {
            $executions++;

            return Response::fromJson(['ok' => true]);
        });

        $response = $middleware->process(
            new Request('POST', '/orders', ['Idempotency-Key' => 'in-flight-key'], '{"amount":100}'),
            $handler,
        );

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        self::assertSame(0, $executions);
    }

    /** @return array<string, array{string}> */
    public static function safeMethodsProvider(): array
    {
        return [
            'GET' => ['GET'],
            'HEAD' => ['HEAD'],
            'OPTIONS' => ['OPTIONS'],
        ];
    }

    #[DataProvider('safeMethodsProvider')]
    public function testSafeMethodsAreIgnoredEvenWhenRequireKeyIsEnabled(string $method): void
    {
        $cache = new ArrayAdapter();
        $locks = new LockManager(new InMemoryLockStore());
        $middleware = new IdempotencyMiddleware($cache, $locks, requireKey: true);

        $executions = 0;
        $handler = $this->handler(function () use (&$executions): ResponseInterface {
            $executions++;

            return Response::fromJson(['hits' => $executions]);
        });

        $first = $middleware->process(new Request($method, '/orders', ['Idempotency-Key' => 'safe-key']), $handler);
        $second = $middleware->process(new Request($method, '/orders'), $handler);

        self::assertSame(200, $first->getStatusCode());
        self::assertSame(200, $second->getStatusCode());
        self::assertSame('', $first->getHeaderLine('Idempotency-Replayed'));
        self::assertSame('', $second->getHeaderLine('Idempotency-Replayed'));
        self::assertSame(2, $executions);
    }

    public function testMissingKeyReturns400WhenRequiredAndPassesThroughOtherwise(): void
    {
        $cache = new ArrayAdapter();
        $locks = new LockManager(new InMemoryLockStore());

        $executions = 0;
        $handler = $this->handler(function () use (&$executions): ResponseInterface {
            $executions++;

            return Response::fromJson(['hits' => $executions], 201);
        });

        $strict = new IdempotencyMiddleware($cache, $locks, requireKey: true);
        $rejected = $strict->process(new Request('POST', '/orders', [], '{"x":1}'), $handler);
        self::assertSame(400, $rejected->getStatusCode());
        self::assertSame('application/problem+json', $rejected->getHeaderLine('Content-Type'));
        self::assertSame(0, $executions);

        $optional = new IdempotencyMiddleware($cache, $locks, requireKey: false);
        $first = $optional->process(new Request('POST', '/orders', [], '{"x":1}'), $handler);
        $second = $optional->process(new Request('POST', '/orders', [], '{"x":1}'), $handler);
        self::assertSame(201, $first->getStatusCode());
        self::assertSame(201, $second->getStatusCode());
        self::assertSame(2, $executions);
    }

    public function testReleasesLockAndSkipsCachingWhenHandlerThrows(): void
    {
        $cache = new ArrayAdapter();
        $locks = new LockManager(new InMemoryLockStore());
        $middleware = new IdempotencyMiddleware($cache, $locks);

        $attempts = 0;
        $handler = $this->handler(function () use (&$attempts): ResponseInterface {
            $attempts++;
            if ($attempts === 1) {
                throw new RuntimeException('transient error');
            }

            return Response::fromJson(['recovered' => true], 201);
        });

        try {
            $middleware->process(
                new Request('POST', '/orders', ['Idempotency-Key' => 'retryable'], '{"x":1}'),
                $handler,
            );
            self::fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $e) {
            self::assertSame('transient error', $e->getMessage());
        }

        $retry = $middleware->process(
            new Request('POST', '/orders', ['Idempotency-Key' => 'retryable'], '{"x":1}'),
            $handler,
        );

        self::assertSame(201, $retry->getStatusCode());
        self::assertSame('', $retry->getHeaderLine('Idempotency-Replayed'));
        self::assertSame('{"recovered":true}', (string) $retry->getBody());
        self::assertSame(2, $attempts);
    }

    /** @param callable(ServerRequestInterface): ResponseInterface $fn */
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
