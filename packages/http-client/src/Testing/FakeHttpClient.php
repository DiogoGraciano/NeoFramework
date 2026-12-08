<?php
declare(strict_types=1);

namespace NeoFramework\HttpClient\Testing;

use GuzzleHttp\Psr7\Response;
use NeoFramework\HttpClient\Exceptions\HttpRequestException;
use NeoFramework\HttpClient\HttpResponse;
use PHPUnit\Framework\Assert;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Throwable;

/**
 * Transporte PSR-18 em memória para testes determinísticos com stubs por wildcard,
 * sequências de resposta, bloqueio de requisições avulsas e asserções.
 */
final class FakeHttpClient implements ClientInterface
{
    /** @var array<string,mixed> */
    private array $stubs = [];

    /** @var list<mixed> */
    private array $sequence = [];

    private bool $preventStray = false;

    /** @var list<array{request:RequestInterface,response:?ResponseInterface,exception:?\Throwable}> */
    private array $recorded = [];

    /**
     * @param array<string,mixed> $stubs
     */
    public function __construct(array $stubs = [], bool $preventStrayRequests = false)
    {
        if ($stubs !== []) {
            $this->fake($stubs);
        }

        $this->preventStray = $preventStrayRequests;
    }

    /**
     * @param array<string,mixed> $stubs
     */
    public function fake(array $stubs): self
    {
        foreach ($stubs as $pattern => $stub) {
            $key = is_string($pattern) ? $pattern : '*';
            $this->stubs[$key] = $stub;
        }

        return $this;
    }

    /**
     * @param list<mixed> $responses
     */
    public function sequence(array $responses): self
    {
        $this->sequence = [...$this->sequence, ...array_values($responses)];

        return $this;
    }

    public function preventStrayRequests(bool $prevent = true): self
    {
        $this->preventStray = $prevent;

        return $this;
    }

    /**
     * @param array<string,string|list<string>> $headers
     */
    public static function response(mixed $body = '', int $status = 200, array $headers = []): ResponseInterface
    {
        if (is_array($body)) {
            return self::json($body, $status, $headers);
        }

        $payload = $body instanceof StreamInterface || is_string($body)
            ? $body
            : ($body === null ? '' : (string) $body);

        return new Response($status, $headers, $payload);
    }

    /**
     * @param array<string,string|list<string>> $headers
     */
    public static function json(mixed $data, int $status = 200, array $headers = []): ResponseInterface
    {
        $hasContentType = false;
        foreach (array_keys($headers) as $headerName) {
            if (strtolower($headerName) === 'content-type') {
                $hasContentType = true;

                break;
            }
        }

        if (!$hasContentType) {
            $headers['Content-Type'] = 'application/json';
        }

        return new Response($status, $headers, json_encode($data, JSON_THROW_ON_ERROR));
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $matched = false;
        $stub = $this->resolveStub($request, $matched);

        if (!$matched && $this->preventStray) {
            throw new HttpRequestException(
                $request,
                null,
                sprintf('Stray HTTP request blocked: %s %s', $request->getMethod(), (string) $request->getUri()),
            );
        }

        try {
            $response = $this->evaluateStub($stub, $request);
        } catch (Throwable $exception) {
            $this->recorded[] = [
                'request' => $request,
                'response' => null,
                'exception' => $exception,
            ];

            throw $exception;
        }

        $this->recorded[] = [
            'request' => $request,
            'response' => $response,
            'exception' => null,
        ];

        return $response;
    }

    /**
     * @return list<array{request:RequestInterface,response:?ResponseInterface,exception:?\Throwable}>
     */
    public function recorded(): array
    {
        return $this->recorded;
    }

    /**
     * @param (callable(RequestInterface,?ResponseInterface=,?Throwable=):bool)|null $callback
     */
    public function assertSent(?callable $callback = null): void
    {
        $matched = 0;

        foreach ($this->recorded as $entry) {
            if ($callback === null || $callback($entry['request'], $entry['response'], $entry['exception'])) {
                $matched++;
            }
        }

        Assert::assertGreaterThan(
            0,
            $matched,
            $callback === null ? 'No HTTP requests were sent.' : 'No matching HTTP request was sent.',
        );
    }

    /**
     * @param callable(RequestInterface,?ResponseInterface=,?Throwable=):bool $callback
     */
    public function assertNotSent(callable $callback): void
    {
        $unexpected = [];

        foreach ($this->recorded as $entry) {
            if ($callback($entry['request'], $entry['response'], $entry['exception'])) {
                $unexpected[] = sprintf('%s %s', $entry['request']->getMethod(), (string) $entry['request']->getUri());
            }
        }

        Assert::assertCount(
            0,
            $unexpected,
            'Unexpected HTTP request(s) were sent: ' . implode(', ', $unexpected),
        );
    }

    public function assertSentCount(int $count): void
    {
        Assert::assertCount(
            $count,
            $this->recorded,
            sprintf('Expected %d HTTP request(s), got %d.', $count, count($this->recorded)),
        );
    }

    public function assertNothingSent(): void
    {
        Assert::assertCount(0, $this->recorded, 'Expected no HTTP requests to be sent.');
    }

    public function reset(): void
    {
        $this->stubs = [];
        $this->sequence = [];
        $this->recorded = [];
    }

    private function resolveStub(RequestInterface $request, bool &$matched = false): mixed
    {
        if ($this->sequence !== []) {
            $matched = true;

            return array_shift($this->sequence);
        }

        $url = (string) $request->getUri();
        $method = strtoupper($request->getMethod());

        foreach ($this->stubs as $pattern => $stub) {
            if (!$this->matchesPattern($pattern, $method, $url)) {
                continue;
            }

            $matched = true;

            if (is_array($stub) && self::isStubSequence($stub)) {
                $next = array_shift($stub);
                if ($stub === []) {
                    unset($this->stubs[$pattern]);
                } else {
                    $this->stubs[$pattern] = $stub;
                }

                return $next;
            }

            return $stub;
        }

        return null;
    }

    private function evaluateStub(mixed $stub, RequestInterface $request): ResponseInterface
    {
        if ($stub === null) {
            return self::response();
        }

        if ($stub instanceof Throwable) {
            throw $stub;
        }

        if ($stub instanceof ResponseInterface) {
            return $stub;
        }

        if ($stub instanceof HttpResponse) {
            return $stub->toPsrResponse();
        }

        if (is_callable($stub)) {
            $result = $stub($request);

            return $this->evaluateStub($result, $request);
        }

        if (is_array($stub)) {
            return self::json($stub);
        }

        return self::response($stub);
    }

    private function matchesPattern(string $pattern, string $method, string $url): bool
    {
        if (preg_match('/^(GET|POST|PUT|PATCH|DELETE|HEAD|OPTIONS)\s+(.+)$/i', $pattern, $matches) === 1) {
            if (strtoupper($matches[1]) !== $method) {
                return false;
            }

            $pattern = $matches[2];
        }

        if ($pattern === '*') {
            return true;
        }

        $regex = '#^' . str_replace('\*', '.*', preg_quote($pattern, '#')) . '$#';

        if (preg_match($regex, $url) === 1) {
            return true;
        }

        if (!str_contains($pattern, '://') && !str_starts_with($pattern, '*')) {
            $withoutScheme = preg_replace('#^https?://#i', '', $url) ?? $url;

            return preg_match($regex, $withoutScheme) === 1;
        }

        return false;
    }

    /**
     * Distingue sequência de stubs (`[Response, Response]`) de payload JSON (`['ok' => true]`).
     *
     * @param array<mixed> $stub
     */
    private static function isStubSequence(array $stub): bool
    {
        if ($stub === [] || !array_is_list($stub)) {
            return false;
        }

        foreach ($stub as $item) {
            if (
                !$item instanceof ResponseInterface
                && !$item instanceof HttpResponse
                && !$item instanceof Throwable
                && !is_callable($item)
            ) {
                return false;
            }
        }

        return true;
    }
}
