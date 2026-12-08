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
use Workerman\Protocols\Http\Request as WorkermanHttpRequest;

/**
 * Subclasse PSR-7 direta de `Workerman\Protocols\Http\Request`, registrada via
 * `Workerman\Protocols\Http::requestClass()`.
 *
 * Permite que `Http::decode()` instancie um único objeto PSR-7 já validado pelo
 * `Http::input()` nativo do Workerman, eliminando o wrapper intermediário
 * (`WorkermanServerRequest`) sem reescrever o parser HTTP/1.1 nem perder a
 * imutabilidade PSR-7.
 */
final class WorkermanPsr7Request extends WorkermanHttpRequest implements FastServerRequestInterface
{
    private string $psrMethod = 'GET';
    private string $psrProtocol = '1.1';
    private string $psrScheme = 'http';
    private string $psrHost = '127.0.0.1';
    private ?int $psrPort = null;
    private string $psrPath = '/';
    private string $psrQuery = '';
    private string $psrTarget = '/';
    private string $psrRemoteAddr = '';

    private ?UriInterface $psrUri = null;
    private ?string $psrRequestTarget = null;
    private ?StreamInterface $psrBody = null;

    /** @var array<string,list<string>>|null */
    private ?array $psrHeaders = null;
    /** @var array<string,string> */
    private array $psrHeaderNames = [];

    /** @var array<string,mixed>|null */
    private ?array $psrServerParams = null;
    /** @var array<string,string>|null */
    private ?array $psrCookieParams = null;
    /** @var array<string,mixed>|null */
    private ?array $psrQueryParams = null;
    /** @var array<string,mixed>|null */
    private ?array $psrUploadedFiles = null;
    /** @var array<string,mixed>|object|null */
    private array|object|null $psrParsedBody = null;
    private bool $psrParsedBodyLoaded = false;

    /** @var array<string,mixed> */
    private array $psrAttributes = [];
    private ?RouteDefinition $lazyRoute = null;
    private bool $hasLazyScope = false;
    private bool $unshared = false;

    public function __clone(): void
    {
        $this->unshared = false;
    }

    /**
     * Extrai apenas o bloco bruto de headers (`rawHead`) para consulta em cache.
     *
     * @internal
     */
    public function rawHeadSlice(): string
    {
        $headEnd = strpos($this->buffer, "\r\n\r\n");

        return $headEnd === false ? $this->buffer : substr($this->buffer, 0, $headEnd);
    }

    /**
     * Hidrata todos os campos escalares a partir de uma entrada já validada do cache de `rawHead`.
     *
     * @internal
     */
    public function hydrateFastContext(
        string $method,
        string $target,
        string $path,
        string $query,
        string $protocol,
        string $scheme,
        string $host,
        ?int $port,
        string $remoteAddr,
    ): void {
        $this->psrMethod = $method;
        $this->psrTarget = $target;
        $this->psrPath = $path;
        $this->psrQuery = $query;
        $this->psrProtocol = $protocol;
        $this->psrScheme = $scheme;
        $this->psrHost = $host;
        $this->psrPort = $port;
        $this->psrRemoteAddr = $remoteAddr;
        $this->unshared = true;
    }

    /**
     * Faz o parsing rápido da request line direto de `$this->buffer` em uma única
     * passada e retorna o bloco bruto de headers (`rawHead`) sem acionar `parseHeaders()`.
     *
     * @internal
     */
    public function parseFastLine(): string
    {
        $buf = $this->buffer;
        $lineEnd = strpos($buf, "\r\n");
        if ($lineEnd !== false) {
            $sp1 = strpos($buf, ' ');
            if ($sp1 !== false && $sp1 < $lineEnd) {
                $this->psrMethod = substr($buf, 0, $sp1);
                $sp2 = strpos($buf, ' ', $sp1 + 1);
                if ($sp2 !== false && $sp2 < $lineEnd) {
                    $target = substr($buf, $sp1 + 1, $sp2 - $sp1 - 1);
                    $this->psrTarget = $target !== '' ? $target : '/';
                    $qPos = strpos($this->psrTarget, '?');
                    if ($qPos === false) {
                        $this->psrPath = $this->psrTarget;
                        $this->psrQuery = '';
                    } else {
                        $path = substr($this->psrTarget, 0, $qPos);
                        $this->psrPath = $path !== '' ? $path : '/';
                        $this->psrQuery = substr($this->psrTarget, $qPos + 1);
                    }
                    $protoStart = $sp2 + 6; // pula " HTTP/"
                    $this->psrProtocol = $protoStart < $lineEnd
                        ? substr($buf, $protoStart, $lineEnd - $protoStart)
                        : '1.1';
                }
            }
        }

        $this->unshared = true;
        $headEnd = strpos($buf, "\r\n\r\n");

        return $headEnd === false ? $buf : substr($buf, 0, $headEnd);
    }

    /**
     * Completa scheme/host/port/remoteAddr já validados pelo `WorkermanWorker`.
     *
     * @internal
     */
    public function configureRuntimeContext(string $scheme, string $host, ?int $port, string $remoteAddr): void
    {
        $this->psrScheme = $scheme;
        $this->psrHost = $host;
        $this->psrPort = $port;
        $this->psrRemoteAddr = $remoteAddr;
    }

    /** @internal */
    public function rawHost(): string
    {
        return $this->psrUri !== null ? $this->psrUri->getHost() : $this->psrHost;
    }

    /** @internal */
    public function rawPath(): string
    {
        return $this->psrUri !== null ? $this->psrUri->getPath() : $this->psrPath;
    }

    /** @internal */
    public function hasCustomAttributes(): bool
    {
        return $this->psrAttributes !== [];
    }

    /** @internal */
    public function rawQuery(): string
    {
        return $this->psrQuery;
    }

    /** @internal */
    public function rawTarget(): string
    {
        return $this->psrTarget;
    }

    /** @internal */
    public function attachInitialAttribute(string $name, mixed $value, bool $keepUnshared = false): self
    {
        if ($this->unshared) {
            $this->psrAttributes[$name] = $value;
            $this->unshared = $keepUnshared;

            return $this;
        }

        $clone = clone $this;
        $clone->psrAttributes[$name] = $value;

        return $clone;
    }

    /** @internal */
    public function attachRouteAttributes(string $routeKey, mixed $route, string $varsKey, array $variables): self
    {
        if ($this->unshared) {
            $this->psrAttributes[$routeKey] = $route;
            $this->psrAttributes[$varsKey] = $variables;
            $this->unshared = false;

            return $this;
        }

        $clone = clone $this;
        $clone->psrAttributes[$routeKey] = $route;
        $clone->psrAttributes[$varsKey] = $variables;

        return $clone;
    }

    /** @internal */
    public function attachKernelAndRoute(
        string $scopeKey,
        mixed $scope,
        string $routeKey,
        mixed $route,
        string $varsKey,
        array $variables,
    ): self {
        if ($this->unshared) {
            $this->psrAttributes[$scopeKey] = $scope;
            $this->psrAttributes[$routeKey] = $route;
            $this->psrAttributes[$varsKey] = $variables;
            $this->unshared = false;

            return $this;
        }

        $clone = clone $this;
        $clone->psrAttributes[$scopeKey] = $scope;
        $clone->psrAttributes[$routeKey] = $route;
        $clone->psrAttributes[$varsKey] = $variables;

        return $clone;
    }

    /** @internal */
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
        return $this->psrProtocol;
    }

    public function withProtocolVersion(string $version): MessageInterface
    {
        if ($this->psrProtocol === $version) {
            return $this;
        }

        $clone = clone $this;
        $clone->psrProtocol = $version;

        return $clone;
    }

    public function getHeaders(): array
    {
        $this->loadPsrHeaders();

        return $this->psrHeaders ?? [];
    }

    public function hasHeader(string $name): bool
    {
        $lower = strtolower($name);
        if ($this->psrHeaders === null) {
            return $this->readSingleNativeHeader($lower) !== null;
        }

        return isset($this->psrHeaderNames[$lower]);
    }

    public function getHeader(string $name): array
    {
        $lower = strtolower($name);
        if ($this->psrHeaders === null) {
            $value = $this->readSingleNativeHeader($lower);

            return $value === null ? [] : [$value];
        }

        if (!isset($this->psrHeaderNames[$lower])) {
            return [];
        }

        return $this->psrHeaders[$this->psrHeaderNames[$lower]];
    }

    public function getHeaderLine(string $name): string
    {
        $lower = strtolower($name);
        if ($this->psrHeaders === null) {
            return $this->readSingleNativeHeader($lower) ?? '';
        }

        if (!isset($this->psrHeaderNames[$lower])) {
            return '';
        }

        return implode(', ', $this->psrHeaders[$this->psrHeaderNames[$lower]]);
    }

    public function withHeader(string $name, $value): MessageInterface
    {
        RuntimeHttp::assertHeaderName($name);
        $values = RuntimeHttp::normalizeHeaderValues($value);

        $clone = clone $this;
        $clone->loadPsrHeaders();
        $lower = strtolower($name);
        if (isset($clone->psrHeaderNames[$lower])) {
            unset($clone->psrHeaders[$clone->psrHeaderNames[$lower]]);
        }
        $clone->psrHeaderNames[$lower] = $name;
        $clone->psrHeaders[$name] = $values;

        return $clone;
    }

    public function withAddedHeader(string $name, $value): MessageInterface
    {
        RuntimeHttp::assertHeaderName($name);
        $values = RuntimeHttp::normalizeHeaderValues($value);

        $clone = clone $this;
        $clone->loadPsrHeaders();
        $lower = strtolower($name);
        if (isset($clone->psrHeaderNames[$lower])) {
            $key = $clone->psrHeaderNames[$lower];
            $clone->psrHeaders[$key] = [...$clone->psrHeaders[$key], ...$values];
        } else {
            $clone->psrHeaderNames[$lower] = $name;
            $clone->psrHeaders[$name] = $values;
        }

        return $clone;
    }

    public function withoutHeader(string $name): MessageInterface
    {
        $clone = clone $this;
        $clone->loadPsrHeaders();
        $lower = strtolower($name);
        if (isset($clone->psrHeaderNames[$lower])) {
            unset($clone->psrHeaders[$clone->psrHeaderNames[$lower]], $clone->psrHeaderNames[$lower]);
        }

        return $clone;
    }

    public function getBody(): StreamInterface
    {
        return $this->psrBody ??= new StringStream(parent::rawBody());
    }

    public function withBody(StreamInterface $body): MessageInterface
    {
        if ($body === $this->psrBody) {
            return $this;
        }

        $clone = clone $this;
        $clone->psrBody = $body;

        return $clone;
    }

    public function getRequestTarget(): string
    {
        return $this->psrRequestTarget ?? $this->psrTarget;
    }

    public function withRequestTarget(string $requestTarget): RequestInterface
    {
        $clone = clone $this;
        $clone->psrRequestTarget = $requestTarget;

        return $clone;
    }

    public function getMethod(): string
    {
        return $this->psrMethod;
    }

    public function withMethod(string $method): RequestInterface
    {
        if ($this->psrMethod === $method) {
            return $this;
        }

        $clone = clone $this;
        $clone->psrMethod = $method;

        return $clone;
    }

    public function getUri(): UriInterface
    {
        return $this->psrUri ??= new SimpleUri($this->psrScheme, $this->psrHost, $this->psrPort, $this->psrPath, $this->psrQuery);
    }

    public function withUri(UriInterface $uri, bool $preserveHost = false): RequestInterface
    {
        $clone = clone $this;
        $clone->psrUri = $uri;

        if (!$preserveHost || !$clone->hasHeader('Host')) {
            $host = $uri->getHost();
            if ($host !== '') {
                $port = $uri->getPort();
                if ($port !== null) {
                    $host .= ':' . $port;
                }
                $clone->loadPsrHeaders();
                if (isset($clone->psrHeaderNames['host'])) {
                    unset($clone->psrHeaders[$clone->psrHeaderNames['host']]);
                }
                $clone->psrHeaderNames['host'] = 'Host';
                $clone->psrHeaders['Host'] = [$host];
            }
        }

        return $clone;
    }

    public function getServerParams(): array
    {
        if ($this->psrServerParams === null) {
            $remoteAddr = $this->psrRemoteAddr;
            if ($remoteAddr === '' && $this->connection !== null) {
                $remoteAddr = $this->connection->getRemoteIp();
            }

            $this->psrServerParams = [
                'REQUEST_METHOD' => $this->psrMethod,
                'REQUEST_URI' => $this->psrTarget,
                'QUERY_STRING' => $this->psrQuery,
                'SERVER_PROTOCOL' => 'HTTP/' . $this->psrProtocol,
                'HTTP_HOST' => $this->psrPort !== null ? $this->psrHost . ':' . $this->psrPort : $this->psrHost,
                'REMOTE_ADDR' => $remoteAddr,
            ];
        }

        return $this->psrServerParams;
    }

    public function getCookieParams(): array
    {
        if ($this->psrCookieParams === null) {
            $raw = parent::cookie();
            $this->psrCookieParams = is_array($raw) ? $raw : [];
        }

        return $this->psrCookieParams;
    }

    public function withCookieParams(array $cookies): ServerRequestInterface
    {
        $clone = clone $this;
        $clone->psrCookieParams = $cookies;

        return $clone;
    }

    public function getQueryParams(): array
    {
        if ($this->psrQueryParams === null) {
            if ($this->psrQuery === '') {
                $this->psrQueryParams = [];
            } else {
                $raw = parent::get();
                $this->psrQueryParams = is_array($raw) ? $raw : [];
            }
        }

        return $this->psrQueryParams;
    }

    public function withQueryParams(array $query): ServerRequestInterface
    {
        $clone = clone $this;
        $clone->psrQueryParams = $query;

        return $clone;
    }

    public function getUploadedFiles(): array
    {
        if ($this->psrUploadedFiles === null) {
            $raw = parent::file();
            $this->psrUploadedFiles = is_array($raw) && $raw !== [] ? RuntimeHttp::normalizeUploadedFiles($raw) : [];
        }

        return $this->psrUploadedFiles;
    }

    public function withUploadedFiles(array $uploadedFiles): ServerRequestInterface
    {
        $clone = clone $this;
        $clone->psrUploadedFiles = $uploadedFiles;

        return $clone;
    }

    public function getParsedBody()
    {
        if (!$this->psrParsedBodyLoaded) {
            $raw = parent::post();
            $this->psrParsedBody = is_array($raw) && $raw !== [] ? $raw : null;
            $this->psrParsedBodyLoaded = true;
        }

        return $this->psrParsedBody;
    }

    public function withParsedBody($data): ServerRequestInterface
    {
        if ($data !== null && !is_array($data) && !is_object($data)) {
            throw new \InvalidArgumentException('Parsed body must be an array, an object, or null.');
        }

        $clone = clone $this;
        $clone->psrParsedBody = $data;
        $clone->psrParsedBodyLoaded = true;

        return $clone;
    }

    public function getAttributes(): array
    {
        if ($this->lazyRoute !== null || $this->hasLazyScope) {
            $this->materializeLazyAttributes();
        }

        return $this->psrAttributes;
    }

    public function getAttribute(string $name, $default = null)
    {
        if (array_key_exists($name, $this->psrAttributes)) {
            return $this->psrAttributes[$name];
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
        $clone->psrAttributes[$name] = $value;

        return $clone;
    }

    /**
     * @param array<string,mixed> $attributes
     */
    public function withAttributes(array $attributes): self
    {
        $clone = clone $this;
        if ($clone->lazyRoute !== null || $clone->hasLazyScope) {
            $clone->materializeLazyAttributes();
        }
        foreach ($attributes as $name => $value) {
            $clone->psrAttributes[$name] = $value;
        }

        return $clone;
    }

    public function withoutAttribute(string $name): ServerRequestInterface
    {
        $clone = clone $this;
        if ($clone->lazyRoute !== null || $clone->hasLazyScope) {
            $clone->materializeLazyAttributes();
        }
        if (!array_key_exists($name, $clone->psrAttributes)) {
            return $this;
        }

        unset($clone->psrAttributes[$name]);

        return $clone;
    }

    private function materializeLazyAttributes(): void
    {
        if ($this->hasLazyScope) {
            $this->hasLazyScope = false;
            if (!array_key_exists(RequestAttributes::SCOPE, $this->psrAttributes)) {
                $scope = RequestScopeContext::current();
                if ($scope !== null) {
                    $this->psrAttributes[RequestAttributes::SCOPE] = $scope;
                }
            }
        }
        if ($this->lazyRoute !== null) {
            $route = $this->lazyRoute;
            $this->lazyRoute = null;
            if (!array_key_exists(RequestAttributes::ROUTE, $this->psrAttributes)) {
                $this->psrAttributes[RequestAttributes::ROUTE] = $route;
            }
            if (!array_key_exists(RequestAttributes::ROUTE_VARIABLES, $this->psrAttributes)) {
                $this->psrAttributes[RequestAttributes::ROUTE_VARIABLES] = [];
            }
        }
    }

    private function readSingleNativeHeader(string $lowerName): ?string
    {
        $val = parent::header($lowerName);
        if (is_string($val)) {
            return $val;
        }

        return is_array($val) ? implode(', ', array_map('strval', $val)) : null;
    }

    private function loadPsrHeaders(): void
    {
        if ($this->psrHeaders !== null) {
            return;
        }

        $this->psrHeaders = [];
        $this->psrHeaderNames = [];

        $raw = parent::header();
        if (!is_array($raw)) {
            return;
        }

        foreach ($raw as $name => $value) {
            if (!is_string($name)) {
                continue;
            }
            $lower = strtolower($name);
            $this->psrHeaderNames[$lower] = $name;
            $this->psrHeaders[$name] = is_array($value) ? array_values(array_map('strval', $value)) : [(string) $value];
        }
    }
}
