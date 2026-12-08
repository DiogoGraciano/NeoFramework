<?php
declare(strict_types=1);

namespace NeoFramework\HttpClient;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\ClientInterface as GuzzleClientInterface;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\RequestOptions;
use InvalidArgumentException;
use NeoFramework\Core\Observability\NullTracer;
use NeoFramework\Core\Observability\TracerInterface;
use NeoFramework\HttpClient\Events\HttpRequestFailed;
use NeoFramework\HttpClient\Events\HttpRequestSending;
use NeoFramework\HttpClient\Events\HttpResponseReceived;
use NeoFramework\HttpClient\Exceptions\CircuitOpenException;
use NeoFramework\HttpClient\Exceptions\HttpRequestException;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use SensitiveParameter;
use Throwable;

/**
 * Cliente HTTP PSR-18 imutável e fluente com suporte a retry, circuit breaker,
 * tracing, logging com redação de headers e eventos PSR-14.
 */
final class HttpClient
{
    private ClientInterface $client;
    private bool $usingDefaultClient;
    private string $baseUri = '';

    /** @var array<string,string|list<string>> */
    private array $headers = [];

    /** @var array<string,mixed> */
    private array $query = [];

    private string $bodyFormat = 'json';
    private ?float $timeout = null;
    private ?RetryPolicy $retryPolicy = null;
    private ?CircuitBreaker $circuitBreaker = null;
    private ?string $circuitServiceKey = null;
    private TracerInterface $tracer;
    private LoggerInterface $logger;
    private ?EventDispatcherInterface $dispatcher = null;
    private HeaderRedactor $redactor;

    public function __construct(?ClientInterface $client = null)
    {
        if ($client === null) {
            $this->client = new GuzzleClient();
            $this->usingDefaultClient = true;
        } else {
            $this->client = $client;
            $this->usingDefaultClient = false;
        }

        $this->tracer = new NullTracer();
        $this->logger = new NullLogger();
        $this->redactor = new HeaderRedactor();
    }

    public function withBaseUri(string $baseUri): self
    {
        $clone = clone $this;
        $clone->baseUri = $baseUri;

        return $clone;
    }

    /**
     * @param array<string,string|list<string>> $headers
     */
    public function withHeaders(array $headers): self
    {
        $clone = clone $this;
        $clone->headers = self::mergeHeaders($clone->headers, $headers);

        return $clone;
    }

    public function withHeader(string $name, string $value): self
    {
        return $this->withHeaders([$name => $value]);
    }

    public function withBearerToken(#[SensitiveParameter] string $token): self
    {
        return $this->withHeader('Authorization', 'Bearer ' . $token);
    }

    public function withBasicAuth(string $username, #[SensitiveParameter] string $password): self
    {
        return $this->withHeader('Authorization', 'Basic ' . base64_encode($username . ':' . $password));
    }

    /**
     * @param array<string,mixed> $query
     */
    public function withQuery(array $query): self
    {
        $clone = clone $this;
        $clone->query = array_replace($clone->query, $query);

        return $clone;
    }

    public function asJson(): self
    {
        $clone = clone $this;
        $clone->bodyFormat = 'json';
        $clone->headers = self::mergeHeaders($clone->headers, [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ]);

        return $clone;
    }

    public function asForm(): self
    {
        $clone = clone $this;
        $clone->bodyFormat = 'form';
        $clone->headers = self::mergeHeaders($clone->headers, [
            'Content-Type' => 'application/x-www-form-urlencoded',
        ]);

        return $clone;
    }

    public function withTimeout(float $seconds): self
    {
        if ($seconds <= 0) {
            throw new InvalidArgumentException('Timeout must be greater than zero.');
        }

        $clone = clone $this;
        $clone->timeout = $seconds;

        if ($clone->usingDefaultClient) {
            $clone->client = new GuzzleClient([RequestOptions::TIMEOUT => $seconds]);
        }

        return $clone;
    }

    public function withRetry(RetryPolicy $retry): self
    {
        $clone = clone $this;
        $clone->retryPolicy = $retry;

        return $clone;
    }

    public function withCircuitBreaker(CircuitBreaker $breaker, ?string $serviceKey = null): self
    {
        $clone = clone $this;
        $clone->circuitBreaker = $breaker;
        $clone->circuitServiceKey = $serviceKey;

        return $clone;
    }

    public function withTracer(TracerInterface $tracer): self
    {
        $clone = clone $this;
        $clone->tracer = $tracer;

        return $clone;
    }

    public function withLogger(LoggerInterface $logger): self
    {
        $clone = clone $this;
        $clone->logger = $logger;

        return $clone;
    }

    public function withDispatcher(EventDispatcherInterface $dispatcher): self
    {
        $clone = clone $this;
        $clone->dispatcher = $dispatcher;

        return $clone;
    }

    public function withRedactor(HeaderRedactor $redactor): self
    {
        $clone = clone $this;
        $clone->redactor = $redactor;

        return $clone;
    }

    /**
     * @param array<string,mixed> $query
     */
    public function get(string $uri, array $query = []): HttpResponse
    {
        return $this->request('GET', $uri, $query === [] ? [] : ['query' => $query]);
    }

    public function post(string $uri, mixed $data = null): HttpResponse
    {
        return $this->request('POST', $uri, $data === null ? [] : ['body' => $data]);
    }

    public function put(string $uri, mixed $data = null): HttpResponse
    {
        return $this->request('PUT', $uri, $data === null ? [] : ['body' => $data]);
    }

    public function patch(string $uri, mixed $data = null): HttpResponse
    {
        return $this->request('PATCH', $uri, $data === null ? [] : ['body' => $data]);
    }

    public function delete(string $uri, mixed $data = null): HttpResponse
    {
        return $this->request('DELETE', $uri, $data === null ? [] : ['body' => $data]);
    }

    /**
     * @param array<string,mixed> $query
     */
    public function head(string $uri, array $query = []): HttpResponse
    {
        return $this->request('HEAD', $uri, $query === [] ? [] : ['query' => $query]);
    }

    /**
     * Constrói e envia uma requisição HTTP com opções (`headers`, `query`, `json`, `form_params`, `body`).
     *
     * @param array<string,mixed> $options
     */
    public function request(string $method, string $uri, array $options = []): HttpResponse
    {
        $headers = $this->headers;
        if (isset($options['headers']) && is_array($options['headers'])) {
            /** @var array<string,string|list<string>> $optionHeaders */
            $optionHeaders = $options['headers'];
            $headers = self::mergeHeaders($headers, $optionHeaders);
        }

        $targetUri = new Uri($uri);
        if (isset($options['query']) && is_array($options['query']) && $options['query'] !== []) {
            $targetUri = self::appendQuery($targetUri, $options['query']);
        }

        [$body, $headers] = $this->buildBodyAndHeaders($options, $headers);

        $request = new Request(strtoupper($method), $targetUri, $headers, $body);

        return $this->send($request);
    }

    /**
     * Executa uma requisição PSR-7 aplicando defaults do cliente, circuit breaker,
     * retry, tracing, logging e eventos PSR-14.
     *
     * @throws CircuitOpenException
     * @throws HttpRequestException
     */
    public function send(RequestInterface $request): HttpResponse
    {
        $prepared = $this->prepareRequest($request);
        $safeUrl = self::sanitizeUrl($prepared->getUri());
        $serviceKey = $this->circuitServiceKey !== null && $this->circuitServiceKey !== ''
            ? $this->circuitServiceKey
            : CircuitBreaker::serviceKeyForUri($prepared->getUri());

        $span = $this->tracer->startSpan('http.client', [
            'http.method' => $prepared->getMethod(),
            'http.url' => $safeUrl,
        ]);

        try {
            if ($this->circuitBreaker !== null) {
                try {
                    $this->circuitBreaker->guard($serviceKey);
                } catch (CircuitOpenException $exception) {
                    $this->logger->warning('HTTP request blocked by open circuit breaker', [
                        'method' => $prepared->getMethod(),
                        'url' => $safeUrl,
                        'service' => $serviceKey,
                    ]);

                    throw $exception;
                }
            }

            $maxAttempts = $this->retryPolicy !== null ? $this->retryPolicy->maxAttempts : 1;
            $redactedHeaders = $this->redactor->redact($prepared->getHeaders());

            for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                if ($attempt > 1) {
                    $stream = $prepared->getBody();
                    if ($stream->isSeekable()) {
                        $stream->rewind();
                    }
                }

                $this->dispatcher?->dispatch(new HttpRequestSending($prepared, $redactedHeaders, $attempt));
                $this->logger->debug('HTTP request sending', [
                    'method' => $prepared->getMethod(),
                    'url' => $safeUrl,
                    'attempt' => $attempt,
                    'headers' => $redactedHeaders,
                ]);

                $startNs = hrtime(true);

                try {
                    $response = $this->dispatchTransport($prepared);
                } catch (Throwable $exception) {
                    $durationMs = (hrtime(true) - $startNs) / 1_000_000;
                    $this->dispatcher?->dispatch(new HttpRequestFailed($prepared, $exception, $durationMs, $attempt));
                    $this->logger->error('HTTP request failed', [
                        'method' => $prepared->getMethod(),
                        'url' => $safeUrl,
                        'attempt' => $attempt,
                        'duration_ms' => round($durationMs, 2),
                        'exception' => $exception->getMessage(),
                        'headers' => $redactedHeaders,
                    ]);

                    if ($this->retryPolicy !== null && $this->retryPolicy->shouldRetryException($exception, $attempt)) {
                        $this->retryPolicy->sleep($this->retryPolicy->delayForAttempt($attempt));

                        continue;
                    }

                    $this->circuitBreaker?->recordFailure($serviceKey);

                    if ($exception instanceof HttpRequestException) {
                        throw $exception;
                    }

                    throw new HttpRequestException(
                        $prepared,
                        null,
                        $exception->getMessage(),
                        (int) $exception->getCode(),
                        $exception,
                    );
                }

                $durationMs = (hrtime(true) - $startNs) / 1_000_000;
                $this->dispatcher?->dispatch(new HttpResponseReceived($prepared, $response, $durationMs, $attempt));
                $this->logger->info('HTTP response received', [
                    'method' => $prepared->getMethod(),
                    'url' => $safeUrl,
                    'status' => $response->getStatusCode(),
                    'duration_ms' => round($durationMs, 2),
                    'attempt' => $attempt,
                    'headers' => $this->redactor->redact($response->getHeaders()),
                ]);

                if ($this->retryPolicy !== null && $this->retryPolicy->shouldRetryResponse($response, $attempt)) {
                    $this->retryPolicy->sleep($this->retryPolicy->delayForAttempt($attempt, $response));

                    continue;
                }

                if ($this->circuitBreaker !== null) {
                    if ($response->getStatusCode() >= 500) {
                        $this->circuitBreaker->recordFailure($serviceKey);
                    } else {
                        $this->circuitBreaker->recordSuccess($serviceKey);
                    }
                }

                $span->setAttribute('http.status_code', $response->getStatusCode());

                return new HttpResponse($response, $prepared);
            }

            // Inalcançável com $maxAttempts >= 1, mantido para garantir retorno exaustivo.
            throw new HttpRequestException($prepared, null, 'HTTP request failed after exhausting retry attempts.');
        } catch (Throwable $exception) {
            $span->recordException($exception);

            throw $exception;
        } finally {
            $span->end();
        }
    }

    private function dispatchTransport(RequestInterface $request): ResponseInterface
    {
        if ($this->timeout !== null && $this->client instanceof GuzzleClientInterface) {
            return $this->client->send($request, [
                RequestOptions::SYNCHRONOUS => true,
                RequestOptions::ALLOW_REDIRECTS => false,
                RequestOptions::HTTP_ERRORS => false,
                RequestOptions::TIMEOUT => $this->timeout,
            ]);
        }

        return $this->client->sendRequest($request);
    }

    private function prepareRequest(RequestInterface $request): RequestInterface
    {
        $uri = $request->getUri();
        $resolvedUri = $this->resolveUri($uri);

        if ($this->query !== []) {
            $existingQuery = [];
            parse_str($resolvedUri->getQuery(), $existingQuery);
            $mergedQuery = array_replace($this->query, $existingQuery);
            $resolvedUri = $resolvedUri->withQuery(http_build_query($mergedQuery, '', '&', PHP_QUERY_RFC3986));
        }

        if ((string) $resolvedUri !== (string) $uri) {
            $preserveHost = $uri->getScheme() !== '';
            $request = $request->withUri($resolvedUri, $preserveHost);
        }

        foreach ($this->headers as $name => $value) {
            if (!$request->hasHeader($name)) {
                $request = $request->withHeader($name, $value);
            }
        }

        return $request;
    }

    private function resolveUri(UriInterface $uri): UriInterface
    {
        if ($uri->getScheme() !== '' || $this->baseUri === '') {
            return $uri;
        }

        $base = new Uri($this->baseUri);

        if ($uri->getAuthority() !== '') {
            return $uri->withScheme($base->getScheme());
        }

        $basePath = $base->getPath();
        $relPath = $uri->getPath();

        if ($relPath === '') {
            $path = $basePath;
        } else {
            $trimmedBase = rtrim($basePath, '/');
            $trimmedRel = ltrim($relPath, '/');
            $path = $trimmedRel === ''
                ? ($trimmedBase === '' ? '/' : $trimmedBase . '/')
                : $trimmedBase . '/' . $trimmedRel;
            $path = UriResolver::removeDotSegments($path);
        }

        $baseQuery = [];
        parse_str($base->getQuery(), $baseQuery);
        $relQuery = [];
        parse_str($uri->getQuery(), $relQuery);
        $mergedQuery = array_replace($baseQuery, $relQuery);
        $queryString = $mergedQuery === [] ? '' : http_build_query($mergedQuery, '', '&', PHP_QUERY_RFC3986);

        return $base
            ->withPath($path)
            ->withQuery($queryString)
            ->withFragment($uri->getFragment() !== '' ? $uri->getFragment() : $base->getFragment());
    }

    /**
     * @param array<string,mixed> $options
     * @param array<string,string|list<string>> $headers
     * @return array{0:StreamInterface|string|null,1:array<string,string|list<string>>}
     */
    private function buildBodyAndHeaders(array $options, array $headers): array
    {
        if (array_key_exists('json', $options)) {
            if (!self::hasHeader($headers, 'Content-Type')) {
                $headers['Content-Type'] = 'application/json';
            }

            return [json_encode($options['json'], JSON_THROW_ON_ERROR), $headers];
        }

        if (array_key_exists('form_params', $options) || array_key_exists('form', $options)) {
            $formParams = $options['form_params'] ?? $options['form'];
            if (!self::hasHeader($headers, 'Content-Type')) {
                $headers['Content-Type'] = 'application/x-www-form-urlencoded';
            }

            $encoded = is_array($formParams)
                ? http_build_query($formParams, '', '&', PHP_QUERY_RFC3986)
                : (string) $formParams;

            return [$encoded, $headers];
        }

        if (!array_key_exists('body', $options) || $options['body'] === null) {
            return [null, $headers];
        }

        $rawBody = $options['body'];

        if ($rawBody instanceof StreamInterface || is_string($rawBody)) {
            return [$rawBody, $headers];
        }

        if (is_resource($rawBody)) {
            return [Utils::streamFor($rawBody), $headers];
        }

        if (is_array($rawBody)) {
            if ($this->bodyFormat === 'form') {
                if (!self::hasHeader($headers, 'Content-Type')) {
                    $headers['Content-Type'] = 'application/x-www-form-urlencoded';
                }

                return [http_build_query($rawBody, '', '&', PHP_QUERY_RFC3986), $headers];
            }

            if (!self::hasHeader($headers, 'Content-Type')) {
                $headers['Content-Type'] = 'application/json';
            }

            return [json_encode($rawBody, JSON_THROW_ON_ERROR), $headers];
        }

        throw new InvalidArgumentException('Unsupported request body type.');
    }

    /**
     * @param array<string,mixed> $query
     */
    private static function appendQuery(UriInterface $uri, array $query): UriInterface
    {
        $existing = [];
        parse_str($uri->getQuery(), $existing);
        $merged = array_replace($existing, $query);

        return $uri->withQuery(http_build_query($merged, '', '&', PHP_QUERY_RFC3986));
    }

    /**
     * @param array<string,string|list<string>> $existing
     * @param array<string,string|list<string>> $incoming
     * @return array<string,string|list<string>>
     */
    private static function mergeHeaders(array $existing, array $incoming): array
    {
        foreach ($incoming as $name => $value) {
            $lower = strtolower($name);
            foreach (array_keys($existing) as $currentName) {
                if (strtolower($currentName) === $lower) {
                    unset($existing[$currentName]);
                }
            }
            $existing[$name] = $value;
        }

        return $existing;
    }

    /**
     * @param array<string,string|list<string>> $headers
     */
    private static function hasHeader(array $headers, string $name): bool
    {
        $target = strtolower($name);
        foreach (array_keys($headers) as $headerName) {
            if (strtolower($headerName) === $target) {
                return true;
            }
        }

        return false;
    }

    private static function sanitizeUrl(UriInterface $uri): string
    {
        return (string) ($uri->getUserInfo() !== '' ? $uri->withUserInfo('') : $uri);
    }
}
