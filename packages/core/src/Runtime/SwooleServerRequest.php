<?php

declare(strict_types=1);

namespace NeoFramework\Core\Runtime;

use NeoFramework\Core\Http\SimpleUri;
use NeoFramework\Core\Http\StringStream;
use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;

/**
 * Adapter PSR-7 ServerRequestInterface lazy sobre `Swoole\Http\Request`.
 *
 * Mantém 100% de imutabilidade e conformidade com PSR-7, mas evita alocar
 * `GuzzleHttp\Psr7\ServerRequest`, `Uri`, streams e clones redundantes quando
 * o controller não lê body, headers, cookies ou uploads.
 */
final class SwooleServerRequest implements ServerRequestInterface
{
    private string $method;
    private string $protocol;
    private ?UriInterface $uri = null;
    private ?string $requestTarget = null;
    private ?StreamInterface $body = null;

    /** @var array<string,list<string>>|null */
    private ?array $headers = null;
    /** @var array<string,string> */
    private array $headerNames = [];

    /** @var array<string,mixed>|null */
    private ?array $serverParams = null;
    /** @var array<string,string>|null */
    private ?array $cookieParams = null;
    /** @var array<string,mixed>|null */
    private ?array $queryParams = null;
    /** @var array<string,mixed>|null */
    private ?array $uploadedFiles = null;
    /** @var array<string,mixed>|object|null */
    private array|object|null $parsedBody = null;
    private bool $parsedBodyLoaded = false;

    /** @var array<string,mixed> */
    private array $attributes = [];

    /**
     * @param array<string,mixed> $rawHeaders
     */
    public function __construct(
        private readonly object $native,
        private readonly array $rawHeaders,
        string $method,
        private readonly string $scheme,
        private readonly string $host,
        private readonly ?int $port,
        private readonly string $path,
        private readonly string $query,
        private readonly string $target,
        private readonly string $remoteAddr = '',
        string $protocol = '1.1',
    ) {
        $this->method = $method;
        $this->protocol = $protocol !== '' ? $protocol : '1.1';
    }

    public function getProtocolVersion(): string
    {
        return $this->protocol;
    }

    public function withProtocolVersion(string $version): MessageInterface
    {
        if ($this->protocol === $version) {
            return $this;
        }

        $clone = clone $this;
        $clone->protocol = $version;

        return $clone;
    }

    public function getHeaders(): array
    {
        $this->loadHeaders();

        return $this->headers ?? [];
    }

    public function hasHeader(string $name): bool
    {
        $lower = strtolower($name);
        if ($this->headers === null) {
            return array_key_exists($lower, $this->rawHeaders);
        }

        return isset($this->headerNames[$lower]);
    }

    public function getHeader(string $name): array
    {
        $lower = strtolower($name);
        if ($this->headers === null) {
            if (!array_key_exists($lower, $this->rawHeaders)) {
                return [];
            }
            $value = $this->rawHeaders[$lower];

            return is_array($value) ? array_values(array_map('strval', $value)) : [(string) $value];
        }

        if (!isset($this->headerNames[$lower])) {
            return [];
        }

        return $this->headers[$this->headerNames[$lower]];
    }

    public function getHeaderLine(string $name): string
    {
        $lower = strtolower($name);
        if ($this->headers === null) {
            if (!array_key_exists($lower, $this->rawHeaders)) {
                return '';
            }
            $value = $this->rawHeaders[$lower];

            return is_array($value) ? implode(', ', array_map('strval', $value)) : (string) $value;
        }

        if (!isset($this->headerNames[$lower])) {
            return '';
        }

        return implode(', ', $this->headers[$this->headerNames[$lower]]);
    }

    public function withHeader(string $name, $value): MessageInterface
    {
        RuntimeHttp::assertHeaderName($name);
        $values = RuntimeHttp::normalizeHeaderValues($value);

        $clone = clone $this;
        $clone->loadHeaders();
        $lower = strtolower($name);
        if (isset($clone->headerNames[$lower])) {
            unset($clone->headers[$clone->headerNames[$lower]]);
        }
        $clone->headerNames[$lower] = $name;
        $clone->headers[$name] = $values;

        return $clone;
    }

    public function withAddedHeader(string $name, $value): MessageInterface
    {
        RuntimeHttp::assertHeaderName($name);
        $values = RuntimeHttp::normalizeHeaderValues($value);

        $clone = clone $this;
        $clone->loadHeaders();
        $lower = strtolower($name);
        if (isset($clone->headerNames[$lower])) {
            $key = $clone->headerNames[$lower];
            $clone->headers[$key] = [...$clone->headers[$key], ...$values];
        } else {
            $clone->headerNames[$lower] = $name;
            $clone->headers[$name] = $values;
        }

        return $clone;
    }

    public function withoutHeader(string $name): MessageInterface
    {
        $clone = clone $this;
        $clone->loadHeaders();
        $lower = strtolower($name);
        if (isset($clone->headerNames[$lower])) {
            unset($clone->headers[$clone->headerNames[$lower]], $clone->headerNames[$lower]);
        }

        return $clone;
    }

    public function getBody(): StreamInterface
    {
        if ($this->body === null) {
            $raw = method_exists($this->native, 'rawContent') ? (string) ($this->native->rawContent() ?: '') : '';
            $this->body = new StringStream($raw);
        }

        return $this->body;
    }

    public function withBody(StreamInterface $body): MessageInterface
    {
        if ($body === $this->body) {
            return $this;
        }

        $clone = clone $this;
        $clone->body = $body;

        return $clone;
    }

    public function getRequestTarget(): string
    {
        return $this->requestTarget ?? $this->target;
    }

    public function withRequestTarget(string $requestTarget): RequestInterface
    {
        $clone = clone $this;
        $clone->requestTarget = $requestTarget;

        return $clone;
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function withMethod(string $method): RequestInterface
    {
        if ($this->method === $method) {
            return $this;
        }

        $clone = clone $this;
        $clone->method = $method;

        return $clone;
    }

    public function getUri(): UriInterface
    {
        return $this->uri ??= new SimpleUri($this->scheme, $this->host, $this->port, $this->path, $this->query);
    }

    public function withUri(UriInterface $uri, bool $preserveHost = false): RequestInterface
    {
        $clone = clone $this;
        $clone->uri = $uri;

        if (!$preserveHost || !$clone->hasHeader('Host')) {
            $host = $uri->getHost();
            if ($host !== '') {
                $port = $uri->getPort();
                if ($port !== null) {
                    $host .= ':' . $port;
                }
                $clone->loadHeaders();
                if (isset($clone->headerNames['host'])) {
                    unset($clone->headers[$clone->headerNames['host']]);
                }
                $clone->headerNames['host'] = 'Host';
                $clone->headers['Host'] = [$host];
            }
        }

        return $clone;
    }

    public function getServerParams(): array
    {
        return $this->serverParams ??= [
            'REQUEST_METHOD' => $this->method,
            'REQUEST_URI' => $this->target,
            'QUERY_STRING' => $this->query,
            'SERVER_PROTOCOL' => 'HTTP/' . $this->protocol,
            'HTTP_HOST' => $this->port !== null ? $this->host . ':' . $this->port : $this->host,
            'REMOTE_ADDR' => $this->remoteAddr,
        ];
    }

    public function getCookieParams(): array
    {
        if ($this->cookieParams === null) {
            $raw = $this->native->cookie ?? null;
            $this->cookieParams = is_array($raw) ? $raw : [];
        }

        return $this->cookieParams;
    }

    public function withCookieParams(array $cookies): ServerRequestInterface
    {
        $clone = clone $this;
        $clone->cookieParams = $cookies;

        return $clone;
    }

    public function getQueryParams(): array
    {
        if ($this->queryParams === null) {
            if ($this->query === '') {
                $this->queryParams = [];
            } else {
                $raw = $this->native->get ?? null;
                $this->queryParams = is_array($raw) ? $raw : [];
            }
        }

        return $this->queryParams;
    }

    public function withQueryParams(array $query): ServerRequestInterface
    {
        $clone = clone $this;
        $clone->queryParams = $query;

        return $clone;
    }

    public function getUploadedFiles(): array
    {
        if ($this->uploadedFiles === null) {
            $raw = $this->native->files ?? null;
            $this->uploadedFiles = is_array($raw) && $raw !== [] ? RuntimeHttp::normalizeUploadedFiles($raw) : [];
        }

        return $this->uploadedFiles;
    }

    public function withUploadedFiles(array $uploadedFiles): ServerRequestInterface
    {
        $clone = clone $this;
        $clone->uploadedFiles = $uploadedFiles;

        return $clone;
    }

    public function getParsedBody()
    {
        if (!$this->parsedBodyLoaded) {
            $raw = $this->native->post ?? null;
            $this->parsedBody = is_array($raw) && $raw !== [] ? $raw : null;
            $this->parsedBodyLoaded = true;
        }

        return $this->parsedBody;
    }

    public function withParsedBody($data): ServerRequestInterface
    {
        if ($data !== null && !is_array($data) && !is_object($data)) {
            throw new \InvalidArgumentException('Parsed body must be an array, an object, or null.');
        }

        $clone = clone $this;
        $clone->parsedBody = $data;
        $clone->parsedBodyLoaded = true;

        return $clone;
    }

    public function getAttributes(): array
    {
        return $this->attributes;
    }

    public function getAttribute(string $name, $default = null)
    {
        return array_key_exists($name, $this->attributes) ? $this->attributes[$name] : $default;
    }

    public function withAttribute(string $name, $value): ServerRequestInterface
    {
        $clone = clone $this;
        $clone->attributes[$name] = $value;

        return $clone;
    }

    /**
     * Atalho imutável para gravar múltiplos atributos em um único clone.
     *
     * @param array<string,mixed> $attributes
     */
    public function withAttributes(array $attributes): self
    {
        $clone = clone $this;
        foreach ($attributes as $name => $value) {
            $clone->attributes[$name] = $value;
        }

        return $clone;
    }

    public function withoutAttribute(string $name): ServerRequestInterface
    {
        if (!array_key_exists($name, $this->attributes)) {
            return $this;
        }

        $clone = clone $this;
        unset($clone->attributes[$name]);

        return $clone;
    }

    private function loadHeaders(): void
    {
        if ($this->headers !== null) {
            return;
        }

        $this->headers = [];
        $this->headerNames = [];

        foreach ($this->rawHeaders as $name => $value) {
            if (!is_string($name)) {
                continue;
            }
            $lower = strtolower($name);
            $this->headerNames[$lower] = $name;
            $this->headers[$name] = is_array($value) ? array_values(array_map('strval', $value)) : [(string) $value];
        }
    }
}
