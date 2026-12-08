<?php
declare(strict_types=1);

namespace NeoFramework\Core;

use GuzzleHttp\Psr7\CachingStream;
use GuzzleHttp\Psr7\LazyOpenStream;
use GuzzleHttp\Psr7\ServerRequest;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\Utils;
use NeoFramework\Core\Http\BasePath;
use NeoFramework\Core\Http\RequestAttributes;
use NeoFramework\Core\Http\StringStream;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use SimpleXMLElement;

/** PSR-7 server request with NeoFramework convenience accessors. */
final class Request extends ServerRequest
{
    public function __construct(string $method = 'GET', mixed $uri = '/', array $headers = [], mixed $body = null, string $version = '1.1', array $serverParams = [])
    {
        parent::__construct($method, $uri, $headers, $body, $version, $serverParams);
    }

    public static function fromGlobals(): static
    {
        $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $hasBody = (isset($_SERVER['CONTENT_LENGTH']) && $_SERVER['CONTENT_LENGTH'] !== '' && $_SERVER['CONTENT_LENGTH'] !== '0')
            || isset($_SERVER['HTTP_TRANSFER_ENCODING'])
            || !in_array($method, ['GET', 'HEAD', 'OPTIONS', 'TRACE'], true);
        $body = $hasBody ? new CachingStream(new LazyOpenStream('php://input', 'r+')) : new StringStream('');
        $protocol = isset($_SERVER['SERVER_PROTOCOL']) ? str_replace('HTTP/', '', (string) $_SERVER['SERVER_PROTOCOL']) : '1.1';
        $request = new static($method, self::uriFromGlobals($_SERVER), self::getAllHeaders(), $body, $protocol, $_SERVER);

        if ($_COOKIE !== []) {
            $request = $request->withCookieParams($_COOKIE);
        }
        if ($_GET !== []) {
            $request = $request->withQueryParams($_GET);
        }
        if ($_POST !== []) {
            $request = $request->withParsedBody($_POST);
        }
        if ($_FILES !== []) {
            $request = $request->withUploadedFiles(ServerRequest::normalizeFiles($_FILES));
        }

        $basePath = BasePath::resolve($_SERVER);
        if ($basePath !== '') {
            $request = $request->withAttribute(RequestAttributes::BASE_PATH, $basePath);
        }

        return $request;
    }

    /**
     * Converte qualquer `ServerRequestInterface` PSR-7 (ex.: `WorkermanServerRequest`,
     * `SwooleServerRequest` ou Nyholm no RoadRunner) em `NeoFramework\Core\Request`.
     * Usado sob demanda apenas quando o código pede a classe concreta `Request`.
     */
    public static function fromPsr7(ServerRequestInterface $request): self
    {
        if ($request instanceof self) {
            return $request;
        }

        $converted = new self(
            $request->getMethod(),
            $request->getUri(),
            $request->getHeaders(),
            $request->getBody(),
            $request->getProtocolVersion(),
            $request->getServerParams(),
        );

        $cookies = $request->getCookieParams();
        if ($cookies !== []) {
            $converted = $converted->withCookieParams($cookies);
        }

        $query = $request->getQueryParams();
        if ($query !== []) {
            $converted = $converted->withQueryParams($query);
        }

        $parsedBody = $request->getParsedBody();
        if ($parsedBody !== null) {
            $converted = $converted->withParsedBody($parsedBody);
        }

        $files = $request->getUploadedFiles();
        if ($files !== []) {
            $converted = $converted->withUploadedFiles($files);
        }

        foreach ($request->getAttributes() as $name => $value) {
            $converted = $converted->withAttribute($name, $value);
        }

        return $converted;
    }

    public static function isXmlHttpRequest(?ServerRequestInterface $request = null): bool
    {
        $value = $request?->getHeaderLine('X-Requested-With') ?? (string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '');
        return strtolower($value) === 'xmlhttprequest';
    }

    public static function getAllHeaders(): array
    {
        if (function_exists('getallheaders')) {
            return getallheaders() ?: [];
        }
        $headers = [];
        foreach ($_SERVER as $name => $value) {
            if (str_starts_with($name, 'HTTP_')) {
                $headers[str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($name, 5)))))] = $value;
            }
        }
        foreach (['CONTENT_TYPE', 'CONTENT_LENGTH', 'CONTENT_MD5'] as $name) {
            if (isset($_SERVER[$name])) {
                $headers[str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', $name))))] = $_SERVER[$name];
            }
        }
        return $headers;
    }

    /** Prefixo sob o qual a aplicação está montada ('' na raiz). */
    public function basePath(): string { return (string) $this->getAttribute(RequestAttributes::BASE_PATH, ''); }

    public function headerLine(string $name): ?string
    {
        $value = $this->getHeaderLine($name);
        return $value === '' ? null : $value;
    }

    public function get(string $name, bool $sanitized = false): mixed { return $this->value($this->getQueryParams(), $name, $sanitized); }
    public function post(string $name, bool $sanitized = false): mixed
    {
        $body = $this->getParsedBody();
        return $this->value(is_array($body) ? $body : [], $name, $sanitized);
    }
    public function cookie(string $name, bool $sanitized = false): mixed { return $this->value($this->getCookieParams(), $name, $sanitized); }
    public function server(string $name): mixed { return $this->getServerParams()[$name] ?? null; }

    public function getCsrfToken(): ?string
    {
        $token = $this->post('CSRF_TOKEN') ?? $this->headerLine('X-CSRF-TOKEN');
        return is_string($token) ? $token : null;
    }

    public function getArray(bool $sanitized = false): array { return $sanitized ? $this->sanitize($this->getQueryParams()) : $this->getQueryParams(); }
    public function postArray(bool $sanitized = false): array
    {
        $body = $this->getParsedBody();
        $body = is_array($body) ? $body : [];
        return $sanitized ? $this->sanitize($body) : $body;
    }
    public function cookieArray(bool $sanitized = false): array { return $sanitized ? $this->sanitize($this->getCookieParams()) : $this->getCookieParams(); }
    public function serverArray(): array { return $this->getServerParams(); }
    public function filesArray(): array { return $this->getUploadedFiles(); }
    public function file(string $name): UploadedFileInterface|array|null { return $this->getUploadedFiles()[$name] ?? null; }
    public function bodyString(): string { return (string) $this->getBody(); }
    public function withJsonBody(mixed $data): static
    {
        return $this->withHeader('Content-Type', 'application/json')->withBody(Utils::streamFor(json_encode($data, JSON_THROW_ON_ERROR)));
    }
    public function withXmlBody(SimpleXMLElement $xml): static
    {
        return $this->withHeader('Content-Type', 'application/xml')->withBody(Utils::streamFor($xml->asXML() ?: ''));
    }
    public function getBodyAsJson(bool $asArray = false): mixed { return json_decode($this->bodyString(), $asArray); }
    public function getBodyAsXml(): SimpleXMLElement|false
    {
        $previous = libxml_use_internal_errors(true);
        try {
            return simplexml_load_string($this->bodyString());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
    public function contentType(): string { return $this->getHeaderLine('Content-Type'); }

    public function all(): array
    {
        $all = array_merge($this->getArray(), $this->postArray());
        if (str_starts_with(strtolower($this->contentType()), 'application/json')) {
            $json = $this->getBodyAsJson(true);
            if (is_array($json)) $all = array_merge($all, $json);
        }
        return array_merge($all, $this->filesArray());
    }

    private static function uriFromGlobals(array $server): Uri
    {
        $scheme = Url::isSecure() ? 'https' : 'http';
        $host = (string) ($server['HTTP_HOST'] ?? $server['SERVER_NAME'] ?? 'localhost');
        $target = (string) ($server['REQUEST_URI'] ?? '/');
        return new Uri($scheme . '://' . $host . ($target === '' ? '/' : $target));
    }
    private function value(array $source, string $name, bool $sanitized): mixed
    {
        $value = $source[$name] ?? null;
        return $sanitized ? $this->sanitize($value) : $value;
    }
    private function sanitize(mixed $value): mixed
    {
        if (is_array($value)) return array_map(fn (mixed $item): mixed => $this->sanitize($item), $value);
        return is_string($value) ? htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8') : $value;
    }
}
