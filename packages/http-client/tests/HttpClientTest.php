<?php
declare(strict_types=1);

namespace NeoFramework\HttpClient\Tests;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use JsonException;
use NeoFramework\Core\Events\EventDispatcher;
use NeoFramework\Core\Events\ListenerProvider;
use NeoFramework\Core\Observability\SpanInterface;
use NeoFramework\Core\Observability\TracerInterface;
use NeoFramework\HttpClient\Events\HttpRequestFailed;
use NeoFramework\HttpClient\Events\HttpRequestSending;
use NeoFramework\HttpClient\Events\HttpResponseReceived;
use NeoFramework\HttpClient\Exceptions\HttpRequestException;
use NeoFramework\HttpClient\HeaderRedactor;
use NeoFramework\HttpClient\HttpClient;
use NeoFramework\HttpClient\HttpResponse;
use NeoFramework\HttpClient\Testing\FakeHttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Throwable;

final class SpySpan implements SpanInterface
{
    /** @var array<string,string|int|float|bool> */
    public array $attributes = [];

    /** @var list<Throwable> */
    public array $exceptions = [];

    public bool $ended = false;

    /**
     * @param array<string,string|int|float|bool> $initialAttributes
     */
    public function __construct(
        public readonly string $name,
        array $initialAttributes = [],
    ) {
        $this->attributes = $initialAttributes;
    }

    public function setAttribute(string $key, string|int|float|bool $value): static
    {
        $this->attributes[$key] = $value;

        return $this;
    }

    public function recordException(Throwable $exception): static
    {
        $this->exceptions[] = $exception;

        return $this;
    }

    public function end(): void
    {
        $this->ended = true;
    }
}

final class SpyTracer implements TracerInterface
{
    /** @var list<SpySpan> */
    public array $spans = [];

    public function startSpan(string $name, array $attributes = []): SpanInterface
    {
        $span = new SpySpan($name, $attributes);
        $this->spans[] = $span;

        return $span;
    }
}

final class SpyLogger extends AbstractLogger
{
    /** @var list<array{level:mixed,message:string,context:array<string,mixed>}> */
    public array $records = [];

    public function log($level, Stringable|string $message, array $context = []): void
    {
        $this->records[] = [
            'level' => $level,
            'message' => (string) $message,
            'context' => $context,
        ];
    }
}

final class HttpClientTest extends TestCase
{
    #[DataProvider('baseUriCases')]
    public function testBaseUriResolution(string $baseUri, string $uri, string $expectedUrl): void
    {
        $fake = new FakeHttpClient(['*' => FakeHttpClient::response('ok')]);
        $client = (new HttpClient($fake))->withBaseUri($baseUri);

        $client->get($uri);

        $recorded = $fake->recorded();
        self::assertCount(1, $recorded);
        self::assertSame($expectedUrl, (string) $recorded[0]['request']->getUri());
    }

    /**
     * @return iterable<string,array{0:string,1:string,2:string}>
     */
    public static function baseUriCases(): iterable
    {
        yield 'domain without trailing slash and leading slash path' => [
            'https://api.example.com',
            '/users',
            'https://api.example.com/users',
        ];
        yield 'base path without trailing slash and leading slash path' => [
            'https://api.example.com/v1',
            '/users',
            'https://api.example.com/v1/users',
        ];
        yield 'base path with trailing slash and relative path' => [
            'https://api.example.com/v1/',
            'users/42',
            'https://api.example.com/v1/users/42',
        ];
        yield 'absolute target ignores baseUri' => [
            'https://api.example.com/v1',
            'https://other.example.net/hook',
            'https://other.example.net/hook',
        ];
        yield 'base query merged with target query' => [
            'https://api.example.com/v1?tenant=acme',
            '/items?page=2',
            'https://api.example.com/v1/items?tenant=acme&page=2',
        ];
    }

    public function testClientIsImmutableAcrossWithCalls(): void
    {
        $fake = new FakeHttpClient(['*' => FakeHttpClient::response('ok')]);
        $base = new HttpClient($fake);
        $configured = $base
            ->withBaseUri('https://api.example.com')
            ->withHeader('X-Tenant', 'acme')
            ->withBearerToken('secret-123');

        self::assertNotSame($base, $configured);

        $base->get('https://plain.example.com/ping');
        $configured->get('/orders');

        $recorded = $fake->recorded();
        self::assertCount(2, $recorded);
        self::assertFalse($recorded[0]['request']->hasHeader('Authorization'));
        self::assertFalse($recorded[0]['request']->hasHeader('X-Tenant'));
        self::assertSame('Bearer secret-123', $recorded[1]['request']->getHeaderLine('Authorization'));
        self::assertSame('acme', $recorded[1]['request']->getHeaderLine('X-Tenant'));
    }

    public function testQueryParamsMergeClientDefaultsUriQueryAndMethodQuery(): void
    {
        $fake = new FakeHttpClient(['*' => FakeHttpClient::response('ok')]);
        $client = (new HttpClient($fake))
            ->withBaseUri('https://api.example.com')
            ->withQuery(['token' => 'abc', 'page' => 1]);

        $client->get('/search?sort=asc', ['page' => 3, 'q' => 'neo']);

        $uri = (string) $fake->recorded()[0]['request']->getUri();
        self::assertSame('https://api.example.com/search?token=abc&page=3&sort=asc&q=neo', $uri);
    }

    public function testJsonAndFormBodiesAndHttpVerbs(): void
    {
        $fake = new FakeHttpClient(['*' => FakeHttpClient::json(['ok' => true])]);
        $base = (new HttpClient($fake))->withBaseUri('https://api.example.com');

        $base->asJson()->post('/users', ['name' => 'Diogo']);
        $base->asForm()->put('/profile', ['bio' => 'PHP dev', 'active' => '1']);
        $base->patch('/users/1', ['name' => 'Updated']);
        $base->delete('/users/1');
        $base->head('/health', ['verbose' => '1']);
        $base->request('POST', '/custom', [
            'headers' => ['X-Custom' => 'yes'],
            'form_params' => ['grant_type' => 'client_credentials'],
        ]);

        $recorded = $fake->recorded();
        self::assertCount(6, $recorded);

        self::assertSame('POST', $recorded[0]['request']->getMethod());
        self::assertSame('application/json', $recorded[0]['request']->getHeaderLine('Content-Type'));
        self::assertSame('application/json', $recorded[0]['request']->getHeaderLine('Accept'));
        self::assertSame('{"name":"Diogo"}', (string) $recorded[0]['request']->getBody());

        self::assertSame('PUT', $recorded[1]['request']->getMethod());
        self::assertSame('application/x-www-form-urlencoded', $recorded[1]['request']->getHeaderLine('Content-Type'));
        self::assertSame('bio=PHP%20dev&active=1', (string) $recorded[1]['request']->getBody());

        self::assertSame('PATCH', $recorded[2]['request']->getMethod());
        self::assertSame('{"name":"Updated"}', (string) $recorded[2]['request']->getBody());

        self::assertSame('DELETE', $recorded[3]['request']->getMethod());
        self::assertSame('', (string) $recorded[3]['request']->getBody());

        self::assertSame('HEAD', $recorded[4]['request']->getMethod());
        self::assertSame('https://api.example.com/health?verbose=1', (string) $recorded[4]['request']->getUri());

        self::assertSame('yes', $recorded[5]['request']->getHeaderLine('X-Custom'));
        self::assertSame('application/x-www-form-urlencoded', $recorded[5]['request']->getHeaderLine('Content-Type'));
        self::assertSame('grant_type=client_credentials', (string) $recorded[5]['request']->getBody());
    }

    public function testBearerAndBasicAuthHeadersWithCaseInsensitiveOverride(): void
    {
        $fake = new FakeHttpClient(['*' => FakeHttpClient::response('ok')]);
        $client = (new HttpClient($fake))
            ->withHeader('authorization', 'Bearer old')
            ->withBasicAuth('alice', 's3cr3t');

        $client->get('https://api.example.com/me');

        $request = $fake->recorded()[0]['request'];
        self::assertSame(['Basic ' . base64_encode('alice:s3cr3t')], $request->getHeader('Authorization'));
    }

    public function testSendRawPsrRequestAppliesClientDefaultsWithoutOverwritingExplicitValues(): void
    {
        $fake = new FakeHttpClient(['*' => FakeHttpClient::response('ok')]);
        $client = (new HttpClient($fake))
            ->withBaseUri('https://api.example.com/v1')
            ->withHeaders(['X-App' => 'neo', 'Accept' => 'application/json'])
            ->withQuery(['v' => '1']);

        $client->send(new Request('GET', '/status', ['Accept' => 'text/plain']));

        $req = $fake->recorded()[0]['request'];
        self::assertSame('https://api.example.com/v1/status?v=1', (string) $req->getUri());
        self::assertSame('neo', $req->getHeaderLine('X-App'));
        self::assertSame('text/plain', $req->getHeaderLine('Accept'));
    }

    public function testTimeoutValidationAndGuzzleTransferOption(): void
    {
        $history = [];
        $mock = new MockHandler([new Response(200, [], 'ok')]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $guzzle = new GuzzleClient(['handler' => $stack]);

        $client = (new HttpClient($guzzle))->withTimeout(2.5);
        $response = $client->get('https://api.example.com/ping');

        self::assertTrue($response->ok());
        self::assertCount(1, $history);
        self::assertSame(2.5, $history[0]['options']['timeout']);
        self::assertFalse($history[0]['options']['http_errors']);
        self::assertFalse($history[0]['options']['allow_redirects']);

        $this->expectException(InvalidArgumentException::class);
        $client->withTimeout(0.0);
    }

    #[DataProvider('responseStatusCases')]
    public function testHttpResponseStatusHelpers(
        int $status,
        bool $ok,
        bool $successful,
        bool $redirect,
        bool $clientError,
        bool $serverError,
        bool $failed,
    ): void {
        $psr = new Response($status, ['X-Trace' => 'abc'], '{"status":"checked"}');
        $response = new HttpResponse($psr, new Request('GET', 'https://api.example.com/check'));

        self::assertSame($status, $response->status());
        self::assertSame($ok, $response->ok());
        self::assertSame($successful, $response->successful());
        self::assertSame($redirect, $response->redirect());
        self::assertSame($clientError, $response->clientError());
        self::assertSame($serverError, $response->serverError());
        self::assertSame($failed, $response->failed());
        self::assertSame('abc', $response->header('X-Trace'));
        self::assertSame(['X-Trace' => ['abc']], $response->headers());
        self::assertSame('{"status":"checked"}', $response->body());
        self::assertSame(['status' => 'checked'], $response->json());
        self::assertSame($psr, $response->toPsrResponse());
    }

    /**
     * @return iterable<string,array{0:int,1:bool,2:bool,3:bool,4:bool,5:bool,6:bool}>
     */
    public static function responseStatusCases(): iterable
    {
        yield '200 OK' => [200, true, true, false, false, false, false];
        yield '201 Created' => [201, false, true, false, false, false, false];
        yield '302 Found' => [302, false, false, true, false, false, false];
        yield '404 Not Found' => [404, false, false, false, true, false, true];
        yield '503 Service Unavailable' => [503, false, false, false, false, true, true];
    }

    public function testHttpResponseJsonEmptyAndInvalidAndThrow(): void
    {
        $empty = new HttpResponse(new Response(204));
        self::assertNull($empty->json());
        self::assertSame($empty, $empty->throw());

        $error = new HttpResponse(
            new Response(422, [], '{"error":"invalid"}'),
            new Request('POST', 'https://api.example.com/users'),
        );

        try {
            $error->throw();
            self::fail('Expected HttpRequestException to be thrown.');
        } catch (HttpRequestException $exception) {
            self::assertSame(422, $exception->getCode());
            self::assertSame('POST', $exception->request->getMethod());
            self::assertSame(422, $exception->response?->getStatusCode());
        }

        $invalidJson = new HttpResponse(new Response(200, [], '<html>not json</html>'));
        $this->expectException(JsonException::class);
        $invalidJson->json();
    }

    public function testTracerRecordsSpanOnSuccessAndExceptionAndEndsInFinally(): void
    {
        $tracer = new SpyTracer();
        $fake = (new FakeHttpClient())->sequence([
            FakeHttpClient::json(['ok' => true], 201),
            new RuntimeException('socket closed'),
        ]);

        $client = (new HttpClient($fake))->withTracer($tracer);

        $response = $client->get('https://user:pass@api.example.com/items?a=1');
        self::assertSame(201, $response->status());

        self::assertCount(1, $tracer->spans);
        self::assertSame('http.client', $tracer->spans[0]->name);
        self::assertSame('GET', $tracer->spans[0]->attributes['http.method']);
        self::assertSame('https://api.example.com/items?a=1', $tracer->spans[0]->attributes['http.url']);
        self::assertSame(201, $tracer->spans[0]->attributes['http.status_code']);
        self::assertSame([], $tracer->spans[0]->exceptions);
        self::assertTrue($tracer->spans[0]->ended);

        try {
            $client->post('https://api.example.com/items', ['x' => 1]);
            self::fail('Expected HttpRequestException.');
        } catch (HttpRequestException $exception) {
            self::assertSame('socket closed', $exception->getMessage());
        }

        self::assertCount(2, $tracer->spans);
        self::assertCount(1, $tracer->spans[1]->exceptions);
        self::assertInstanceOf(HttpRequestException::class, $tracer->spans[1]->exceptions[0]);
        self::assertTrue($tracer->spans[1]->ended);
    }

    public function testLoggerAndEventsRedactSensitiveHeaders(): void
    {
        $logger = new SpyLogger();
        $provider = new ListenerProvider();
        $events = [];
        $provider->on(HttpRequestSending::class, static function (HttpRequestSending $event) use (&$events): void {
            $events[] = $event;
        });
        $provider->on(HttpResponseReceived::class, static function (HttpResponseReceived $event) use (&$events): void {
            $events[] = $event;
        });
        $provider->on(HttpRequestFailed::class, static function (HttpRequestFailed $event) use (&$events): void {
            $events[] = $event;
        });

        $dispatcher = new EventDispatcher($provider);
        $fake = (new FakeHttpClient())->sequence([
            FakeHttpClient::response('ok', 200, ['Set-Cookie' => 'sid=very-secret-cookie', 'X-Req-Id' => 'req-1']),
            new RuntimeException('network error'),
        ]);

        $client = (new HttpClient($fake))
            ->withBearerToken('super-secret-bearer')
            ->withHeader('X-Api-Key', 'secret-api-key')
            ->withHeader('X-Custom-Secret', 'custom-secret-value')
            ->withHeader('X-Trace-Id', 'trace-123')
            ->withLogger($logger)
            ->withDispatcher($dispatcher)
            ->withRedactor(new HeaderRedactor(['X-Custom-Secret']));

        $client->get('https://api.example.com/secret-endpoint');

        try {
            $client->get('https://api.example.com/secret-endpoint');
            self::fail('Expected exception.');
        } catch (HttpRequestException) {
        }

        $serializedLogs = json_encode($logger->records, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('super-secret-bearer', $serializedLogs);
        self::assertStringNotContainsString('secret-api-key', $serializedLogs);
        self::assertStringNotContainsString('custom-secret-value', $serializedLogs);
        self::assertStringNotContainsString('very-secret-cookie', $serializedLogs);
        self::assertStringContainsString('[REDACTED]', $serializedLogs);
        self::assertStringContainsString('trace-123', $serializedLogs);

        self::assertCount(4, $events);
        self::assertInstanceOf(HttpRequestSending::class, $events[0]);
        self::assertSame(['[REDACTED]'], $events[0]->redactedHeaders['Authorization']);
        self::assertSame(['[REDACTED]'], $events[0]->redactedHeaders['X-Api-Key']);
        self::assertSame(['[REDACTED]'], $events[0]->redactedHeaders['X-Custom-Secret']);
        self::assertSame(['trace-123'], $events[0]->redactedHeaders['X-Trace-Id']);
        self::assertSame(1, $events[0]->attempt);

        self::assertInstanceOf(HttpResponseReceived::class, $events[1]);
        self::assertSame(200, $events[1]->response->getStatusCode());
        self::assertGreaterThanOrEqual(0.0, $events[1]->durationMs);

        self::assertInstanceOf(HttpRequestSending::class, $events[2]);
        self::assertInstanceOf(HttpRequestFailed::class, $events[3]);
        self::assertSame('network error', $events[3]->exception->getMessage());
    }
}
