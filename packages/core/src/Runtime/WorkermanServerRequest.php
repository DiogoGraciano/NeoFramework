<?php

declare(strict_types=1);

namespace NeoFramework\Core\Runtime;

use NeoFramework\Core\Http\RequestAttributes;
use NeoFramework\Core\Http\RequestScopeContext;
use NeoFramework\Core\Http\SimpleUri;
use NeoFramework\Core\Http\StringStream;
use NeoFramework\Core\Routing\RouteDefinition;
use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;

/**
 * Adapter PSR-7 ServerRequestInterface lazy sobre `Workerman\Protocols\Http\Request`.
 *
 * Mantém 100% de imutabilidade e conformidade com PSR-7, mas só faz parsing de
 * headers, cookies, query params, POST, uploads e corpo quando algum middleware
 * ou controller realmente os lê.
 */
final class WorkermanServerRequest implements FastServerRequestInterface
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
    private ?RouteDefinition $lazyRoute = null;
    private bool $hasLazyScope = false;
    private bool $unshared;

    public function __construct(
        private readonly object $native,
        string $method,
        private readonly string $scheme,
        private readonly string $host,
        private readonly ?int $port,
        private readonly string $path,
        private readonly string $query,
        private readonly string $target,
        private readonly string $remoteAddr = '',
        string $protocol = '1.1',
        private readonly bool $isNativeWorkerman = false,
        private readonly ?object $connection = null,
        bool $unshared = false,
    ) {
        $this->method = $method;
        $this->protocol = $protocol !== '' ? $protocol : '1.1';
        $this->unshared = $unshared;
    }

    public function __clone(): void
    {
        $this->unshared = false;
    }

    /** @internal */
    public function rawHost(): string
    {
        return $this->uri !== null ? $this->uri->getHost() : $this->host;
    }

    /** @internal */
    public function rawPath(): string
    {
        return $this->uri !== null ? $this->uri->getPath() : $this->path;
    }

    /** @internal */
    public function hasCustomAttributes(): bool
    {
        return $this->attributes !== [];
    }

    /**
     * Anexa o atributo de escopo antes da requisição escapar para middlewares/controllers.
     *
     * @internal
     */
    public function attachInitialAttribute(string $name, mixed $value, bool $keepUnshared = false): self
    {
        if ($this->unshared) {
            $this->attributes[$name] = $value;
            $this->unshared = $keepUnshared;

            return $this;
        }

        $clone = clone $this;
        $clone->attributes[$name] = $value;

        return $clone;
    }

    /**
     * Anexa `ROUTE` e `ROUTE_VARIABLES` antes da requisição chegar a middlewares de rota ou controller.
     *
     * @param array<string,string> $variables
     * @internal
     */
    public function attachRouteAttributes(string $routeKey, mixed $route, string $varsKey, array $variables): self
    {
        if ($this->unshared) {
            $this->attributes[$routeKey] = $route;
            $this->attributes[$varsKey] = $variables;
            $this->unshared = false;

            return $this;
        }

        $clone = clone $this;
        $clone->attributes[$routeKey] = $route;
        $clone->attributes[$varsKey] = $variables;

        return $clone;
    }

    public function attachKernelAndRoute(
        string $scopeKey,
        mixed $scope,
        string $routeKey,
        mixed $route,
        string $varsKey,
        array $variables,
    ): self {
        if ($this->unshared) {
            $this->attributes[$scopeKey] = $scope;
            $this->attributes[$routeKey] = $route;
            $this->attributes[$varsKey] = $variables;
            $this->unshared = false;

            return $this;
        }

        $clone = clone $this;
        $clone->attributes[$scopeKey] = $scope;
        $clone->attributes[$routeKey] = $route;
        $clone->attributes[$varsKey] = $variables;

        return $clone;
    }

    public function attachLazyKernelAndRoute(RouteDefinition $route): self
    {
        if ($this->unshared) {
            $this->lazyRoute = $route;
            $this->hasLazyScope = true;
            $this->unshared = false;

            return $this;
        }

        $clone = clone $this;
        $clone->lazyRoute = $route;
        $clone->hasLazyScope = true;

        return $clone;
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
            return $this->readNativeHeader($lower) !== null;
        }

        return isset($this->headerNames[$lower]);
    }

    public function getHeader(string $name): array
    {
        $lower = strtolower($name);
        if ($this->headers === null) {
            $value = $this->readNativeHeader($lower);

            return $value === null ? [] : [$value];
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
            return $this->readNativeHeader($lower) ?? '';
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
            $raw = ($this->isNativeWorkerman || method_exists($this->native, 'rawBody')) ? (string) $this->native->rawBody() : '';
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
        if ($this->serverParams === null) {
            $remoteAddr = $this->remoteAddr;
            if ($remoteAddr === '' && $this->connection !== null && method_exists($this->connection, 'getRemoteIp')) {
                $remoteAddr = (string) $this->connection->getRemoteIp();
            }

            $this->serverParams = [
                'REQUEST_METHOD' => $this->method,
                'REQUEST_URI' => $this->target,
                'QUERY_STRING' => $this->query,
                'SERVER_PROTOCOL' => 'HTTP/' . $this->protocol,
                'HTTP_HOST' => $this->port !== null ? $this->host . ':' . $this->port : $this->host,
                'REMOTE_ADDR' => $remoteAddr,
            ];
        }

        return $this->serverParams;
    }

    public function getCookieParams(): array
    {
        if ($this->cookieParams === null) {
            $raw = ($this->isNativeWorkerman || method_exists($this->native, 'cookie')) ? $this->native->cookie() : [];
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
                $raw = ($this->isNativeWorkerman || method_exists($this->native, 'get')) ? $this->native->get() : [];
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
            $raw = ($this->isNativeWorkerman || method_exists($this->native, 'file')) ? $this->native->file() : [];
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
            $raw = ($this->isNativeWorkerman || method_exists($this->native, 'post')) ? $this->native->post() : [];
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
        if ($this->lazyRoute !== null || $this->hasLazyScope) {
            $this->materializeLazyAttributes();
        }

        return $this->attributes;
    }

    public function getAttribute(string $name, $default = null)
    {
        if (array_key_exists($name, $this->attributes)) {
            return $this->attributes[$name];
        }
        if ($this->lazyRoute !== null) {
            if ($name === RequestAttributes::ROUTE) {
                return $this->lazyRoute;
            }
            if ($name === RequestAttributes::ROUTE_VARIABLES) {
                return [];
            }
        }
        if ($this->hasLazyScope && $name === RequestAttributes::SCOPE) {
            return RequestScopeContext::current() ?? $default;
        }

        return $default;
    }

    public function withAttribute(string $name, $value): ServerRequestInterface
    {
        $clone = clone $this;
        if ($clone->lazyRoute !== null || $clone->hasLazyScope) {
            $clone->materializeLazyAttributes();
        }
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
        if ($clone->lazyRoute !== null || $clone->hasLazyScope) {
            $clone->materializeLazyAttributes();
        }
        foreach ($attributes as $name => $value) {
            $clone->attributes[$name] = $value;
        }

        return $clone;
    }

    public function withoutAttribute(string $name): ServerRequestInterface
    {
        $clone = clone $this;
        if ($clone->lazyRoute !== null || $clone->hasLazyScope) {
            $clone->materializeLazyAttributes();
        }
        if (!array_key_exists($name, $clone->attributes)) {
            return $this;
        }

        unset($clone->attributes[$name]);

        return $clone;
    }

    private function materializeLazyAttributes(): void
    {
        if ($this->hasLazyScope) {
            $this->hasLazyScope = false;
            if (!array_key_exists(RequestAttributes::SCOPE, $this->attributes)) {
                $scope = RequestScopeContext::current();
                if ($scope !== null) {
                    $this->attributes[RequestAttributes::SCOPE] = $scope;
                }
            }
        }
        if ($this->lazyRoute !== null) {
            $route = $this->lazyRoute;
            $this->lazyRoute = null;
            if (!array_key_exists(RequestAttributes::ROUTE, $this->attributes)) {
                $this->attributes[RequestAttributes::ROUTE] = $route;
            }
            if (!array_key_exists(RequestAttributes::ROUTE_VARIABLES, $this->attributes)) {
                $this->attributes[RequestAttributes::ROUTE_VARIABLES] = [];
            }
        }
    }

    private function readNativeHeader(string $lowerName): ?string
    {
        if (!$this->isNativeWorkerman && !method_exists($this->native, 'header')) {
            return null;
        }

        $val = $this->native->header($lowerName);
        if (is_string($val)) {
            return $val;
        }
        if ($this->isNativeWorkerman) {
            return is_array($val) ? implode(', ', array_map('strval', $val)) : null;
        }
        if (is_array($val)) {
            if ($val !== [] && array_is_list($val)) {
                return implode(', ', array_map('strval', $val));
            }
            // Stubs que ignoram o argumento e devolvem o mapa inteiro de headers.
            foreach ($val as $k => $v) {
                if (is_string($k) && strtolower($k) === $lowerName) {
                    if (is_string($v)) {
                        return $v;
                    }
                    if (is_array($v)) {
                        return implode(', ', array_map('strval', $v));
                    }

                    return null;
                }
            }
        }

        return null;
    }

    private function loadHeaders(): void
    {
        if ($this->headers !== null) {
            return;
        }

        $this->headers = [];
        $this->headerNames = [];

        $raw = ($this->isNativeWorkerman || method_exists($this->native, 'header')) ? $this->native->header() : [];
        if (!is_array($raw)) {
            return;
        }

        foreach ($raw as $name => $value) {
            if (!is_string($name)) {
                continue;
            }
            $lower = strtolower($name);
            $this->headerNames[$lower] = $name;
            $this->headers[$name] = is_array($value) ? array_values(array_map('strval', $value)) : [(string) $value];
        }
    }
}
