<?php

declare(strict_types=1);

namespace NeoFramework\Core\Http;

use Psr\Http\Message\UriInterface;

/**
 * Implementação PSR-7 UriInterface leve, imutável e conforme a RFC 3986.
 *
 * Usa fast-paths baseados em `strspn()` (C nativo, zero regex) para URIs ASCII
 * válidas no hot path de runtimes persistentes, recorrendo à codificação
 * RFC 3986 completa quando há caracteres especiais, UTF-8 ou percent-encoding.
 */
final class SimpleUri implements UriInterface
{
    private const DEFAULT_PORTS = [
        'http' => 80,
        'https' => 443,
    ];

    /** Caracteres RFC 3986 permitidos em host reg-name sem precisar de validação extra. */
    private const SAFE_HOST_CHARS = "abcdefghijklmnopqrstuvwxyz0123456789-._~!$&'()*+,;=";

    /** Caracteres RFC 3986 permitidos em path sem `%` (pchar sem pct-encoded + `/`). */
    private const SAFE_PATH_CHARS = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~!$&'()*+,;=:@/";

    /** Caracteres RFC 3986 permitidos em query/fragment sem `%` (pchar sem pct-encoded + `/` + `?`). */
    private const SAFE_QUERY_CHARS = self::SAFE_PATH_CHARS . '?';

    /** Caracteres RFC 3986 permitidos em userinfo sem `%` (unreserved + sub-delims). */
    private const SAFE_USERINFO_CHARS = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~!$&'()*+,;=";

    private const PATH_ENCODE_REGEX = '/(?:[^a-zA-Z0-9_\-.~!$&\'()*+,;=%:@\/]++|%(?![A-Fa-f0-9]{2}))/';
    private const QUERY_ENCODE_REGEX = '/(?:[^a-zA-Z0-9_\-.~!$&\'()*+,;=%:@\/\?]++|%(?![A-Fa-f0-9]{2}))/';
    private const USERINFO_ENCODE_REGEX = '/(?:[^a-zA-Z0-9_\-.~!$&\'()*+,;=%]++|%(?![A-Fa-f0-9]{2}))/';

    private string $scheme;
    private string $userInfo = '';
    private string $host;
    private ?int $port;
    private string $path;
    private string $query;
    private string $fragment = '';

    public function __construct(
        string $scheme = 'http',
        string $host = '',
        ?int $port = null,
        string $path = '/',
        string $query = '',
    ) {
        $this->scheme = self::filterScheme($scheme);
        $this->host = self::filterHost($host);
        $this->port = self::normalizePort($this->scheme, self::filterPort($port));
        $this->path = self::filterPath($path);
        $this->query = self::filterQueryAndFragment($query);
    }

    public function getScheme(): string
    {
        return $this->scheme;
    }

    public function getAuthority(): string
    {
        if ($this->host === '') {
            return '';
        }

        $authority = $this->userInfo !== '' ? $this->userInfo . '@' . $this->host : $this->host;
        if ($this->port !== null) {
            $authority .= ':' . $this->port;
        }

        return $authority;
    }

    public function getUserInfo(): string
    {
        return $this->userInfo;
    }

    public function getHost(): string
    {
        return $this->host;
    }

    public function getPort(): ?int
    {
        return $this->port;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getQuery(): string
    {
        return $this->query;
    }

    public function getFragment(): string
    {
        return $this->fragment;
    }

    public function withScheme(string $scheme): UriInterface
    {
        $scheme = self::filterScheme($scheme);
        if ($this->scheme === $scheme) {
            return $this;
        }

        $clone = clone $this;
        $clone->scheme = $scheme;
        $clone->port = self::normalizePort($scheme, $clone->port);

        return $clone;
    }

    public function withUserInfo(string $user, ?string $password = null): UriInterface
    {
        $info = self::filterUserInfo($user);
        if ($info !== '' && $password !== null && $password !== '') {
            $info .= ':' . self::filterUserInfo($password);
        }
        if ($this->userInfo === $info) {
            return $this;
        }

        $clone = clone $this;
        $clone->userInfo = $info;

        return $clone;
    }

    public function withHost(string $host): UriInterface
    {
        $host = self::filterHost($host);
        if ($this->host === $host) {
            return $this;
        }

        $clone = clone $this;
        $clone->host = $host;

        return $clone;
    }

    public function withPort(?int $port): UriInterface
    {
        $normalized = self::normalizePort($this->scheme, self::filterPort($port));
        if ($this->port === $normalized) {
            return $this;
        }

        $clone = clone $this;
        $clone->port = $normalized;

        return $clone;
    }

    public function withPath(string $path): UriInterface
    {
        $path = self::filterPath($path);
        if ($this->path === $path) {
            return $this;
        }

        $clone = clone $this;
        $clone->path = $path;

        return $clone;
    }

    public function withQuery(string $query): UriInterface
    {
        $query = self::filterQueryAndFragment(ltrim($query, '?'));
        if ($this->query === $query) {
            return $this;
        }

        $clone = clone $this;
        $clone->query = $query;

        return $clone;
    }

    public function withFragment(string $fragment): UriInterface
    {
        $fragment = self::filterQueryAndFragment(ltrim($fragment, '#'));
        if ($this->fragment === $fragment) {
            return $this;
        }

        $clone = clone $this;
        $clone->fragment = $fragment;

        return $clone;
    }

    public function __toString(): string
    {
        $uri = '';
        if ($this->scheme !== '') {
            $uri .= $this->scheme . ':';
        }

        $authority = $this->getAuthority();
        $path = $this->path;

        if ($authority !== '') {
            $uri .= '//' . $authority;
            // RFC 3986 §3.3 / PSR-7 §3.5: path não vazio com authority deve começar com '/'.
            if ($path !== '' && $path[0] !== '/') {
                $path = '/' . $path;
            }
        } elseif ($path !== '') {
            // PSR-7 §3.5: sem authority, reduz múltiplas barras iniciais para evitar open redirect '//evil.com'.
            if (str_starts_with($path, '//')) {
                $path = '/' . ltrim($path, '/');
            }
        }

        $uri .= $path;

        if ($this->query !== '') {
            $uri .= '?' . $this->query;
        }
        if ($this->fragment !== '') {
            $uri .= '#' . $this->fragment;
        }

        return $uri;
    }

    private static function filterScheme(string $scheme): string
    {
        if ($scheme === 'http' || $scheme === 'https' || $scheme === '') {
            return $scheme;
        }

        $lower = strtolower($scheme);
        if ($lower === 'http' || $lower === 'https') {
            return $lower;
        }

        if (preg_match('/^[a-z][a-z0-9.+-]*$/D', $lower) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid URI scheme: "%s".', $scheme));
        }

        return $lower;
    }

    private static function filterHost(string $host): string
    {
        if ($host === '') {
            return '';
        }

        $lower = strtolower($host);
        if (strspn($lower, self::SAFE_HOST_CHARS) === strlen($lower)) {
            return $lower;
        }

        // Rejeita caracteres de controle, espaços, delimitadores de URI e barras.
        if (preg_match('/[\x00-\x20\x7F\/?#@\\\\]/', $lower) === 1) {
            throw new \InvalidArgumentException(sprintf('Invalid URI host: "%s".', $host));
        }

        if (str_contains($lower, '[') || str_contains($lower, ']')) {
            if ($lower[0] !== '[' || strpos($lower, ']') !== strlen($lower) - 1) {
                throw new \InvalidArgumentException(sprintf('Invalid URI IPv6 host: "%s".', $host));
            }
            $inner = substr($lower, 1, -1);
            // Aceita IPv6 (com ou sem zone ID `%25eth0`).
            $ipPart = explode('%', $inner, 2)[0];
            if (filter_var($ipPart, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                throw new \InvalidArgumentException(sprintf('Invalid URI IPv6 literal: "%s".', $host));
            }

            return $lower;
        }

        if (str_contains($lower, ':')) {
            throw new \InvalidArgumentException(sprintf('Invalid URI host (port must be passed separately): "%s".', $host));
        }

        return $lower;
    }

    private static function filterPort(?int $port): ?int
    {
        if ($port === null) {
            return null;
        }

        if ($port < 1 || $port > 65535) {
            throw new \InvalidArgumentException(sprintf('Invalid port: %d. Must be between 1 and 65535.', $port));
        }

        return $port;
    }

    private static function normalizePort(string $scheme, ?int $port): ?int
    {
        if ($port !== null && (self::DEFAULT_PORTS[$scheme] ?? null) === $port) {
            return null;
        }

        return $port;
    }

    private static function filterPath(string $path): string
    {
        if ($path === '' || strspn($path, self::SAFE_PATH_CHARS) === strlen($path)) {
            return $path;
        }

        return self::encodeComponent(self::PATH_ENCODE_REGEX, $path);
    }

    private static function filterQueryAndFragment(string $value): string
    {
        if ($value === '' || strspn($value, self::SAFE_QUERY_CHARS) === strlen($value)) {
            return $value;
        }

        return self::encodeComponent(self::QUERY_ENCODE_REGEX, $value);
    }

    private static function filterUserInfo(string $component): string
    {
        if ($component === '' || strspn($component, self::SAFE_USERINFO_CHARS) === strlen($component)) {
            return $component;
        }

        return self::encodeComponent(self::USERINFO_ENCODE_REGEX, $component);
    }

    private static function encodeComponent(string $pattern, string $component): string
    {
        $encoded = preg_replace_callback(
            $pattern,
            static fn (array $match): string => rawurlencode($match[0]),
            $component,
        );

        return $encoded ?? $component;
    }
}
