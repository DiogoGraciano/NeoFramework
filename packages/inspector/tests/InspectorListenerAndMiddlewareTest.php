<?php
declare(strict_types=1);

namespace NeoFramework\Inspector\Tests;

use NeoFramework\Core\Auth\SimpleIdentity;
use NeoFramework\Core\Events\CacheAccessed;
use NeoFramework\Core\Events\ExceptionRaised;
use NeoFramework\Core\Events\JobFailed;
use NeoFramework\Core\Events\JobProcessed;
use NeoFramework\Core\Events\JobProcessing;
use NeoFramework\Core\Events\LoginFailed;
use NeoFramework\Core\Events\LoginThrottled;
use NeoFramework\Core\Events\QueryExecuted;
use NeoFramework\Core\Events\RequestReceived;
use NeoFramework\Core\Events\ResponseCreated;
use NeoFramework\Core\Events\UserAuthenticated;
use NeoFramework\Core\Http\RequestAttributes;
use NeoFramework\Core\Http\RequestScope;
use NeoFramework\Core\Http\RequestScopeContext;
use NeoFramework\Core\Jobs\Entity\JobEntity;
use NeoFramework\Core\Request;
use NeoFramework\Core\Response;
use NeoFramework\Core\Routing\RouteDefinition;
use NeoFramework\Inspector\EntryType;
use NeoFramework\Inspector\InspectorListener;
use NeoFramework\Inspector\Middleware\InspectorMiddleware;
use NeoFramework\Inspector\PayloadRedactor;
use NeoFramework\Inspector\Stores\InMemoryEntryStore;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

final class InspectorListenerAndMiddlewareTest extends TestCase
{
    protected function tearDown(): void
    {
        while (($scope = RequestScopeContext::current()) !== null) {
            $scope->reset();
            RequestScopeContext::leave($scope);
        }
    }

    public function testCapturesAllCoreEventsAndRedactsSensitivePayload(): void
    {
        $store = new InMemoryEntryStore();
        $listener = new InspectorListener($store, slowQueryThresholdMs: 50.0);

        $scope = new RequestScope(['neoframework.request_id' => 'req-batch-1']);
        RequestScopeContext::enter($scope);

        try {
            $route = new RouteDefinition('/users/{id}', ['GET'], 'UserController', 'show', name: 'users.show');
            $request = (new Request(
                'GET',
                '/users/42?token=query-secret&page=2',
                [
                    'Authorization' => 'Bearer super-secret-jwt',
                    'Cookie' => 'session_id=abc123',
                    'X-Api-Key' => 'live-api-key',
                    'Accept' => 'application/json',
                ],
            ))->withAttribute(RequestAttributes::ROUTE, $route);

            $response = Response::fromJson(['ok' => true], 201)
                ->withHeader('Set-Cookie', 'sid=xyz; HttpOnly');

            $job = (new JobEntity('App\\Jobs\\SendWelcomeEmail', [
                'email' => 'ana@example.com',
                'password' => 'plain-password',
                'nested' => ['api_key' => 'k-123'],
            ]))->setId('job-99')->setAttempts(2);

            $exception = new RuntimeException('Database connection failed');

            $listener(new RequestReceived($request, 'req-batch-1'));
            $listener(new QueryExecuted('SELECT * FROM users WHERE id = ?', 12.4, 'pgsql'));
            $listener(new QueryExecuted('SELECT * FROM orders', 50.0, 'mysql'));
            $listener(new CacheAccessed(true));
            $listener(new CacheAccessed(false));
            $listener(new JobProcessing($job, 'emails'));
            $listener(new JobProcessed($job, 'emails', 18.5));
            $listener(new JobFailed($job, 'emails', $exception, willRetry: true, durationMs: 25.0));
            $listener(new ExceptionRaised($request, $exception, 500));
            $listener(new UserAuthenticated(new SimpleIdentity('user-42'), 'jwt'));
            $listener(new LoginFailed('ana@example.com', '127.0.0.1'));
            $listener(new LoginThrottled('ana@example.com', '127.0.0.1', 'identifier', 60));
            $listener(new ResponseCreated($request, $response, 42.3));
        } finally {
            $scope->reset();
            RequestScopeContext::leave($scope);
        }

        $timeline = $store->byBatch('req-batch-1');
        self::assertCount(13, $timeline);

        $requests = $store->recent(EntryType::Request, limit: 10);
        self::assertCount(2, $requests);
        $respEntry = $requests[0];
        self::assertSame('201', $respEntry->status);
        self::assertSame(42.3, $respEntry->durationMs);
        self::assertSame('users.show', $respEntry->payload['route']);
        self::assertSame(PayloadRedactor::REDACTED, $respEntry->payload['query']['token']);
        self::assertSame('2', $respEntry->payload['query']['page']);
        self::assertSame(PayloadRedactor::REDACTED, $respEntry->payload['headers']['Authorization']);
        self::assertSame(PayloadRedactor::REDACTED, $respEntry->payload['headers']['Cookie']);
        self::assertSame(PayloadRedactor::REDACTED, $respEntry->payload['headers']['X-Api-Key']);
        self::assertSame(['application/json'], $respEntry->payload['headers']['Accept']);
        self::assertSame(PayloadRedactor::REDACTED, $respEntry->payload['responseHeaders']['Set-Cookie']);

        $queries = $store->recent(EntryType::Query, limit: 10);
        self::assertCount(2, $queries);
        self::assertContains('slow', $queries[0]->tags);
        self::assertContains('connection:mysql', $queries[0]->tags);
        self::assertNotContains('slow', $queries[1]->tags);

        $slowQueries = $store->recent(EntryType::Query, limit: 10, tag: 'slow');
        self::assertCount(1, $slowQueries);
        self::assertSame('SELECT * FROM orders', $slowQueries[0]->summary);

        $cache = $store->recent(EntryType::Cache, limit: 10);
        self::assertCount(2, $cache);
        self::assertSame('miss', $cache[0]->status);
        self::assertSame('hit', $cache[1]->status);

        $jobs = $store->recent(EntryType::Job, limit: 10);
        self::assertCount(3, $jobs);
        self::assertSame('failed', $jobs[0]->status);
        self::assertTrue($jobs[0]->payload['willRetry']);
        self::assertSame('processed', $jobs[1]->status);
        self::assertSame('processing', $jobs[2]->status);
        self::assertSame(PayloadRedactor::REDACTED, $jobs[2]->payload['args']['password']);
        self::assertSame(PayloadRedactor::REDACTED, $jobs[2]->payload['args']['nested']['api_key']);
        self::assertSame('ana@example.com', $jobs[2]->payload['args']['email']);

        $exceptions = $store->recent(EntryType::Exception, limit: 10);
        self::assertCount(1, $exceptions);
        self::assertSame('500', $exceptions[0]->status);
        self::assertStringContainsString('Database connection failed', $exceptions[0]->summary);

        $auth = $store->recent(EntryType::Auth, limit: 10);
        self::assertCount(3, $auth);
        self::assertSame('throttled', $auth[0]->status);
        self::assertSame('failed', $auth[1]->status);
        self::assertSame('authenticated', $auth[2]->status);
    }

    public function testMiddlewareIsolatesBatchesAcrossPersistentRequestsAndCleansUpScope(): void
    {
        $store = new InMemoryEntryStore();
        $listener = new InspectorListener($store);
        $middleware = new InspectorMiddleware(attachHeader: true);

        self::assertNull(RequestScopeContext::current());

        $handler1 = new class ($listener) implements RequestHandlerInterface {
            public function __construct(private readonly InspectorListener $listener)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                ($this->listener)(new QueryExecuted('SELECT 1', 5.0));
                ($this->listener)(new CacheAccessed(true));

                return Response::fromJson([
                    'attr' => $request->getAttribute(InspectorMiddleware::ATTRIBUTE_NAME),
                ]);
            }
        };

        $handler2 = new class ($listener) implements RequestHandlerInterface {
            public function __construct(private readonly InspectorListener $listener)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                ($this->listener)(new QueryExecuted('SELECT 2', 8.0));

                return Response::fromJson([
                    'attr' => $request->getAttribute(InspectorMiddleware::ATTRIBUTE_NAME),
                ]);
            }
        };

        $response1 = $middleware->process(new Request('GET', '/one'), $handler1);
        self::assertNull(RequestScopeContext::current());

        $response2 = $middleware->process(new Request('GET', '/two'), $handler2);
        self::assertNull(RequestScopeContext::current());

        $batch1 = $response1->getHeaderLine(InspectorMiddleware::HEADER_NAME);
        $batch2 = $response2->getHeaderLine(InspectorMiddleware::HEADER_NAME);

        self::assertNotSame('', $batch1);
        self::assertNotSame('', $batch2);
        self::assertNotSame($batch1, $batch2);

        $timeline1 = $store->byBatch($batch1);
        $timeline2 = $store->byBatch($batch2);

        self::assertCount(2, $timeline1);
        self::assertSame('SELECT 1', $timeline1[0]->summary);
        self::assertSame('cache hit', $timeline1[1]->summary);

        self::assertCount(1, $timeline2);
        self::assertSame('SELECT 2', $timeline2[0]->summary);
    }

    public function testMiddlewareCleansUpScopeKeyInExistingScopeOnException(): void
    {
        $middleware = new InspectorMiddleware(attachHeader: false);
        $scope = new RequestScope();
        RequestScopeContext::enter($scope);

        $observedBatchId = null;
        $throwingHandler = new class ($observedBatchId) implements RequestHandlerInterface {
            public function __construct(private mixed &$observedBatchId)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->observedBatchId = RequestScopeContext::current()?->get(InspectorMiddleware::SCOPE_KEY);

                throw new RuntimeException('boom');
            }
        };

        try {
            $middleware->process(new Request('GET', '/fail'), $throwingHandler);
            self::fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        } finally {
            $cleanedValue = $scope->get(InspectorMiddleware::SCOPE_KEY);
            $scope->reset();
            RequestScopeContext::leave($scope);
        }

        self::assertIsString($observedBatchId);
        self::assertNotSame('', $observedBatchId);
        self::assertNull($cleanedValue);
    }

    public function testCustomRecordEventAndEnableToggle(): void
    {
        $store = new InMemoryEntryStore();
        $listener = new InspectorListener($store, enabled: false);

        self::assertFalse($listener->isEnabled());
        self::assertNull($listener->recordEvent(EntryType::Mail, 'Mail to user'));
        $listener(new CacheAccessed(true));
        self::assertSame([], $store->recent());

        $listener->enable();
        self::assertTrue($listener->isEnabled());

        $entry = $listener->recordEvent(
            type: EntryType::HttpClient,
            summary: 'POST https://api.example.com/v1/tokens',
            payload: [
                'headers' => ['Authorization' => 'Bearer abc', 'X-Trace' => 'ok'],
                'body' => ['credit_card' => '4111', 'cvv' => '123', 'cpf' => '000.000.000-00', 'amount' => 99],
            ],
            durationMs: 31.2,
            status: '200',
            tags: ['http-client'],
            batchId: 'custom-batch',
        );

        self::assertNotNull($entry);
        self::assertSame(EntryType::HttpClient, $entry->type);
        self::assertSame('custom-batch', $entry->batchId);
        self::assertSame(PayloadRedactor::REDACTED, $entry->payload['headers']['Authorization']);
        self::assertSame('ok', $entry->payload['headers']['X-Trace']);
        self::assertSame(PayloadRedactor::REDACTED, $entry->payload['body']['credit_card']);
        self::assertSame(PayloadRedactor::REDACTED, $entry->payload['body']['cvv']);
        self::assertSame(PayloadRedactor::REDACTED, $entry->payload['body']['cpf']);
        self::assertSame(99, $entry->payload['body']['amount']);
    }

    public function testPayloadRedactorCoversAllDefaultSensitiveKeysRecursively(): void
    {
        $redactor = new PayloadRedactor();

        $input = [
            'password' => '1',
            'user_passwd' => '2',
            'clientSecret' => '3',
            'access_token' => '4',
            'Authorization' => '5',
            'Cookie' => '6',
            'Set-Cookie' => '7',
            'api_key' => '8',
            'X-ApiKey' => '9',
            'credit_card' => '10',
            'card_number' => '11',
            'cvv' => '12',
            'cpf' => '13',
            'ssn' => '14',
            'safe' => [
                'name' => 'Diogo',
                'nested_password' => 'hidden',
            ],
        ];

        $redacted = $redactor->redact($input);

        foreach ([
            'password',
            'user_passwd',
            'clientSecret',
            'access_token',
            'Authorization',
            'Cookie',
            'Set-Cookie',
            'api_key',
            'X-ApiKey',
            'credit_card',
            'card_number',
            'cvv',
            'cpf',
            'ssn',
        ] as $key) {
            self::assertSame(PayloadRedactor::REDACTED, $redacted[$key], "Expected {$key} to be redacted.");
        }

        self::assertSame('Diogo', $redacted['safe']['name']);
        self::assertSame(PayloadRedactor::REDACTED, $redacted['safe']['nested_password']);
    }
}
