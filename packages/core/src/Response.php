<?php

declare(strict_types=1);

namespace NeoFramework\Core;

use NeoFramework\Core\Abstract\Layout;
use NeoFramework\Core\Http\CacheControl;
use NeoFramework\Core\Http\Cookie;
use NeoFramework\Core\Http\StringStream;
use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * Resposta PSR-7 imutável com helpers de conveniência do NeoFramework.
 *
 * Implementa `ResponseInterface` diretamente sobre `StringStream` para evitar
 * abertura de `php://temp` e validações regex redundantes no hot path.
 */
final class Response implements ResponseInterface
{
    private const PHRASES = [
        100 => 'Continue',
        101 => 'Switching Protocols',
        102 => 'Processing',
        200 => 'OK',
        201 => 'Created',
        202 => 'Accepted',
        203 => 'Non-Authoritative Information',
        204 => 'No Content',
        205 => 'Reset Content',
        206 => 'Partial Content',
        207 => 'Multi-status',
        208 => 'Already Reported',
        300 => 'Multiple Choices',
        301 => 'Moved Permanently',
        302 => 'Found',
        303 => 'See Other',
        304 => 'Not Modified',
        305 => 'Use Proxy',
        307 => 'Temporary Redirect',
        308 => 'Permanent Redirect',
        400 => 'Bad Request',
        401 => 'Unauthorized',
        402 => 'Payment Required',
        403 => 'Forbidden',
        404 => 'Not Found',
        405 => 'Method Not Allowed',
        406 => 'Not Acceptable',
        407 => 'Proxy Authentication Required',
        408 => 'Request Timeout',
        409 => 'Conflict',
        410 => 'Gone',
        411 => 'Length Required',
        412 => 'Precondition Failed',
        413 => 'Payload Too Large',
        414 => 'URI Too Long',
        415 => 'Unsupported Media Type',
        416 => 'Range Not Satisfiable',
        417 => 'Expectation Failed',
        418 => "I'm a teapot",
        421 => 'Misdirected Request',
        422 => 'Unprocessable Entity',
        423 => 'Locked',
        424 => 'Failed Dependency',
        425 => 'Too Early',
        426 => 'Upgrade Required',
        428 => 'Precondition Required',
        429 => 'Too Many Requests',
        431 => 'Request Header Fields Too Large',
        451 => 'Unavailable For Legal Reasons',
        500 => 'Internal Server Error',
        501 => 'Not Implemented',
        502 => 'Bad Gateway',
        503 => 'Service Unavailable',
        504 => 'Gateway Timeout',
        505 => 'HTTP Version Not Supported',
        507 => 'Insufficient Storage',
        508 => 'Loop Detected',
        511 => 'Network Authentication Required',
    ];

    private int $statusCode;
    private string $reasonPhrase;
    private string $protocol;

    /** @var array<string,list<string>> */
    private array $headers = [];

    /** @var array<string,string> */
    private array $headerNames = [];

    private ?StreamInterface $stream = null;
    private ?string $rawBody = null;

    /**
     * @param array<string,string|list<string>> $headers
     */
    public function __construct(
        int $status = 200,
        array $headers = [],
        mixed $body = null,
        string $version = '1.1',
        ?string $reason = null,
    ) {
        if ($status < 100 || $status > 599) {
            throw new \InvalidArgumentException("Invalid HTTP status code: {$status}");
        }

        $this->statusCode = $status;
        $this->reasonPhrase = ($reason !== null && $reason !== '') ? $reason : (self::PHRASES[$status] ?? '');
        $this->protocol = $version;

        if ($headers !== []) {
            foreach ($headers as $name => $value) {
                $name = (string) $name;
                self::assertHeaderName($name);
                $lower = strtolower($name);
                $values = self::normalizeHeaderValues($value);
                if (isset($this->headerNames[$lower])) {
                    $existing = $this->headerNames[$lower];
                    $this->headers[$existing] = [...$this->headers[$existing], ...$values];
                } else {
                    $this->headerNames[$lower] = $name;
                    $this->headers[$name] = $values;
                }
            }
        }

        if ($body instanceof StreamInterface) {
            $this->stream = $body;
        } elseif ($body !== null && $body !== '') {
            if (is_string($body)) {
                $this->rawBody = $body;
            } else {
                $this->stream = \GuzzleHttp\Psr7\Utils::streamFor($body);
            }
        }
    }

    public static function fromJson(mixed $data, int $status = 200): self
    {
        return self::fast($status, 'application/json; charset=UTF-8', json_encode($data, JSON_THROW_ON_ERROR));
    }

    public static function fromText(string $content, int $status = 200): self
    {
        return self::fast($status, 'text/plain; charset=UTF-8', $content);
    }

    public static function fromHtml(string|Layout $content, int $status = 200): self
    {
        $body = $content instanceof Layout ? $content->parse() : $content;

        return self::fast($status, 'text/html; charset=UTF-8', $body);
    }

    private static function fast(int $status, string $contentType, string $body): self
    {
        $response = new self($status);
        $response->headerNames = ['content-type' => 'Content-Type'];
        $response->headers = ['Content-Type' => [$contentType]];
        $response->rawBody = $body;

        return $response;
    }

    /**
     * Atalho interno para anexar um header já validado (ex.: `X-Request-Id`).
     * Preserva 100% da imutabilidade PSR-7 sem regex nem `strtolower`.
     *
     * @internal
     */
    public function withTrustedHeader(string $name, string $lowerName, string $value): self
    {
        $clone = clone $this;
        if (isset($clone->headerNames[$lowerName])) {
            unset($clone->headers[$clone->headerNames[$lowerName]]);
        }
        $clone->headerNames[$lowerName] = $name;
        $clone->headers[$name] = [$value];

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
        return $this->headers;
    }

    public function hasHeader(string $name): bool
    {
        return isset($this->headerNames[strtolower($name)]);
    }

    public function getHeader(string $name): array
    {
        $lower = strtolower($name);
        if (!isset($this->headerNames[$lower])) {
            return [];
        }

        return $this->headers[$this->headerNames[$lower]];
    }

    public function getHeaderLine(string $name): string
    {
        $lower = strtolower($name);
        if (!isset($this->headerNames[$lower])) {
            return '';
        }

        return implode(', ', $this->headers[$this->headerNames[$lower]]);
    }

    public function withHeader(string $name, $value): static
    {
        self::assertHeaderName($name);
        $values = self::normalizeHeaderValues($value);
        $lower = strtolower($name);

        $clone = clone $this;
        if (isset($clone->headerNames[$lower])) {
            unset($clone->headers[$clone->headerNames[$lower]]);
        }
        $clone->headerNames[$lower] = $name;
        $clone->headers[$name] = $values;

        return $clone;
    }

    public function withAddedHeader(string $name, $value): static
    {
        self::assertHeaderName($name);
        $values = self::normalizeHeaderValues($value);
        $lower = strtolower($name);

        $clone = clone $this;
        if (isset($clone->headerNames[$lower])) {
            $existing = $clone->headerNames[$lower];
            $clone->headers[$existing] = [...$clone->headers[$existing], ...$values];
        } else {
            $clone->headerNames[$lower] = $name;
            $clone->headers[$name] = $values;
        }

        return $clone;
    }

    public function withoutHeader(string $name): static
    {
        $lower = strtolower($name);
        if (!isset($this->headerNames[$lower])) {
            return $this;
        }

        $clone = clone $this;
        unset($clone->headers[$clone->headerNames[$lower]], $clone->headerNames[$lower]);

        return $clone;
    }

    public function getBody(): StreamInterface
    {
        if ($this->stream === null) {
            $this->stream = new StringStream($this->rawBody ?? '');
            $this->rawBody = null;
        }

        return $this->stream;
    }

    public function withBody(StreamInterface $body): static
    {
        if ($body === $this->stream) {
            return $this;
        }

        $clone = clone $this;
        $clone->stream = $body;
        $clone->rawBody = null;

        return $clone;
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function withStatus(int $code, string $reasonPhrase = ''): static
    {
        if ($code < 100 || $code > 599) {
            throw new \InvalidArgumentException("Invalid HTTP status code: {$code}");
        }

        $clone = clone $this;
        $clone->statusCode = $code;
        $clone->reasonPhrase = $reasonPhrase !== '' ? $reasonPhrase : (self::PHRASES[$code] ?? '');

        return $clone;
    }

    public function getReasonPhrase(): string
    {
        return $this->reasonPhrase;
    }

    public function getCode(): int { return $this->statusCode; }
    public function getContent(): string { return $this->stream !== null ? (string) $this->stream : ($this->rawBody ?? ''); }

    /**
     * Indica se a resposta continua no estado inicial vazio (`200`, sem headers e sem stream).
     *
     * @internal
     */
    public function isEmptyDefault(): bool
    {
        return $this->stream === null && $this->rawBody === null && $this->headers === [] && $this->statusCode === 200;
    }

    /**
     * Acesso rápido ao conteúdo bruto quando já está em memória (evita alocar `StringStream`).
     *
     * @internal
     */
    public function rawBodyString(): ?string
    {
        if ($this->stream === null) {
            return $this->rawBody ?? '';
        }

        return $this->stream instanceof StringStream ? (string) $this->stream : null;
    }

    /**
     * Serializa direto para HTTP/1.1 keep-alive usando `$headerNames` já normalizado em lowercase.
     *
     * @internal
     */
    public function toHttp11KeepAlive(string $payload, ?string $extraSetCookie = null): ?string
    {
        if (
            isset($this->headerNames['transfer-encoding'])
            || isset($this->headerNames['connection'])
            || isset($this->headerNames['content-length'])
        ) {
            return null;
        }

        $status = $this->statusCode;
        $noBody = ($status >= 100 && $status < 200) || $status === 204 || $status === 304;
        $headers = '';
        foreach ($this->headers as $name => $values) {
            if (count($values) === 1) {
                $headers .= $name . ': ' . $values[0] . "\r\n";
            } else {
                foreach ($values as $value) {
                    $headers .= $name . ': ' . $value . "\r\n";
                }
            }
        }
        if ($extraSetCookie !== null) {
            $headers .= 'Set-Cookie: ' . $extraSetCookie . "\r\n";
        }
        $headers .= "Connection: keep-alive\r\n";
        if (!$noBody) {
            $headers .= 'Content-Length: ' . strlen($payload) . "\r\n";
        }

        return 'HTTP/1.1 ' . $status . ($this->reasonPhrase !== '' ? ' ' . $this->reasonPhrase : '')
            . "\r\n" . $headers . "\r\n" . ($noBody ? '' : $payload);
    }

    public function withContentType(string $type, ?string $charset = null): static
    {
        return $this->withHeader('Content-Type', $charset ? "$type; charset=$charset" : $type);
    }

    public function withExpiration(?string $time): static
    {
        if ($time === null) {
            return $this->withHeader('Expires', '0');
        }

        $timestamp = strtotime($time);
        if ($timestamp === false) {
            throw new \InvalidArgumentException("Invalid expiration time: {$time}");
        }

        return $this->withHeader('Expires', gmdate('D, d M Y H:i:s', $timestamp) . ' GMT');
    }

    public function addContent(object|string|array $content): static
    {
        if ($content instanceof Layout) $content = $content->parse();
        elseif (is_array($content) || is_object($content)) $content = json_encode($content, JSON_THROW_ON_ERROR);
        $this->getBody()->write((string) $content);
        return $this;
    }

    public function json(mixed $data, int $status = 200): static
    {
        return $this->withStatus($status)
            ->withHeader('Content-Type', 'application/json; charset=UTF-8')
            ->withBody(new StringStream(json_encode($data, JSON_THROW_ON_ERROR)));
    }

    public function html(string|Layout $content, int $status = 200): static
    {
        $body = $content instanceof Layout ? $content->parse() : $content;

        return $this->withStatus($status)
            ->withHeader('Content-Type', 'text/html; charset=UTF-8')
            ->withBody(new StringStream($body));
    }

    public function text(string $content, int $status = 200): static
    {
        return $this->withStatus($status)
            ->withHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->withBody(new StringStream($content));
    }

    public function download(string $contents, string $filename, string $mediaType = 'application/octet-stream', int $status = 200): static
    {
        $filename = str_replace(["\r", "\n", '"'], '', basename($filename));
        if ($filename === '') throw new \InvalidArgumentException('A download filename is required.');

        return $this->withStatus($status)
            ->withHeader('Content-Type', $mediaType)
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"; filename*=UTF-8\'\'' . rawurlencode($filename))
            ->withHeader('Content-Length', (string) strlen($contents))
            ->withBody(new StringStream($contents));
    }

    public function go(string $path, int $status = 302): static
    {
        $normalized = str_replace('\\', '/', $path);
        if (str_contains($normalized, '://') || str_starts_with($normalized, '//')) {
            throw new \InvalidArgumentException('go() aceita apenas caminhos internos; use goToSite() para URLs absolutas.');
        }
        return $this->withStatus($status)->withHeader('Location', Url::getUrlBase() . ltrim($normalized, '/'));
    }

    public function goToSite(string $url, int $status = 302): static
    {
        if (!in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) {
            throw new \InvalidArgumentException('goToSite() aceita apenas URLs http ou https.');
        }
        return $this->withStatus($status)->withHeader('Location', $url);
    }

    public function withCookie(string $name, string $value, string|int|\DateTimeInterface|null $expires = null, string $path = '/', ?string $domain = null, bool $secure = false, bool $httpOnly = true, string $sameSite = 'Lax'): static
    {
        return $this->withCookieObject((new Cookie($name, $value, null, $path, $domain, $secure, $httpOnly, $sameSite))->withExpiration($expires));
    }

    /** Os atributos de segurança do cookie são validados na construção do valor. */
    public function withCookieObject(Cookie $cookie): static
    {
        return $this->withAddedHeader('Set-Cookie', $cookie->toHeader());
    }

    public function withoutCookie(string $name, string $path = '/', ?string $domain = null, bool $secure = false): static
    {
        return $this->withCookieObject(Cookie::expiring($name, $path, $domain, $secure));
    }

    public function withCacheControl(CacheControl $cacheControl): static
    {
        return $this->withHeader('Cache-Control', $cacheControl->toHeader());
    }

    public function withEtag(string $etag, bool $weak = false): static
    {
        $etag = '"' . trim($etag, '"') . '"';

        return $this->withHeader('ETag', $weak ? 'W/' . $etag : $etag);
    }

    public function withLastModified(\DateTimeInterface|int $modified): static
    {
        return $this->withHeader('Last-Modified', gmdate('D, d M Y H:i:s T', $modified instanceof \DateTimeInterface ? $modified->getTimestamp() : $modified));
    }

    private static function assertHeaderName(string $name): void
    {
        if ($name === '' || strpbrk($name, "\r\n\0 :") !== false) {
            throw new \InvalidArgumentException("Invalid header name: {$name}");
        }
    }

    /** @return list<string> */
    private static function normalizeHeaderValues(mixed $value): array
    {
        $list = is_array($value) ? $value : [$value];
        if ($list === []) {
            throw new \InvalidArgumentException('Header value cannot be an empty array.');
        }

        $out = [];
        foreach ($list as $item) {
            if (!is_scalar($item)) {
                throw new \InvalidArgumentException('Header value must be scalar.');
            }
            $str = trim((string) $item, " \t");
            if (strpbrk($str, "\r\n\0") !== false) {
                throw new \InvalidArgumentException('Header value contains invalid CR/LF/NUL characters.');
            }
            $out[] = $str;
        }

        return $out;
    }
}
