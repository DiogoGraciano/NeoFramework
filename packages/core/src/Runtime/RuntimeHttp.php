<?php

declare(strict_types=1);

namespace NeoFramework\Core\Runtime;

use GuzzleHttp\Psr7\UploadedFile;

/**
 * Utilitários internos compartilhados pelos adapters HTTP persistentes
 * (`WorkermanWorker`, `SwooleWorker` e seus `ServerRequestInterface` lazy).
 *
 * @internal
 */
final class RuntimeHttp
{
    public const SESSION_ID = '/^[A-Za-z0-9,-]{22,256}$/';

    private const SAFE_HOST_CHARS = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~!$&'()*+,;=";

    /**
     * Faz o parsing seguro do header Host (IPv4, hostname e IPv6 com ou sem porta).
     * Retorna null quando o Host é malformado (RFC 9112 §3.2).
     *
     * @return array{0:string,1:int|null}|null
     */
    public static function parseHostHeader(string $rawHost, string $defaultHost = '127.0.0.1'): ?array
    {
        $rawHost = trim($rawHost, " \t");
        if ($rawHost === '') {
            return [$defaultHost, null];
        }

        if ($rawHost[0] === '[') {
            $end = strpos($rawHost, ']');
            if ($end === false || $end === 1) {
                return null;
            }
            $host = substr($rawHost, 0, $end + 1);
            $ipPart = explode('%', substr($rawHost, 1, $end - 1), 2)[0];
            if (filter_var($ipPart, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                return null;
            }
            $rest = substr($rawHost, $end + 1);
            if ($rest === '') {
                return [$host, null];
            }
            if ($rest[0] !== ':') {
                return null;
            }
            $portStr = substr($rest, 1);
            if ($portStr === '' || !ctype_digit($portStr)) {
                return null;
            }
            $port = (int) $portStr;

            return ($port >= 1 && $port <= 65535) ? [$host, $port] : null;
        }

        $colon = strpos($rawHost, ':');
        if ($colon !== false) {
            $host = substr($rawHost, 0, $colon);
            $portStr = substr($rawHost, $colon + 1);
            if ($host === '' || $portStr === '' || !ctype_digit($portStr)) {
                return null;
            }
            $port = (int) $portStr;
            if ($port < 1 || $port > 65535) {
                return null;
            }
        } else {
            $host = $rawHost;
            $port = null;
        }

        if (strspn($host, self::SAFE_HOST_CHARS) !== strlen($host)) {
            return null;
        }

        return [$host, $port];
    }

    /**
     * Resolve o scheme da requisição confiando em `X-Forwarded-Proto` apenas
     * quando `$remoteAddr` está explicitamente declarado em `TRUSTED_PROXIES`.
     *
     * @param list<string> $trustedProxies
     */
    public static function resolveScheme(?string $forwardedProto, string $remoteAddr, array $trustedProxies): string
    {
        if (
            $forwardedProto !== null
            && $forwardedProto !== ''
            && $trustedProxies !== []
            && $remoteAddr !== ''
            && in_array($remoteAddr, $trustedProxies, true)
            && strtolower($forwardedProto) === 'https'
        ) {
            return 'https';
        }

        return 'http';
    }

    public static function assertHeaderName(string $name): void
    {
        if ($name === '' || strpbrk($name, "\r\n\0 :") !== false) {
            throw new \InvalidArgumentException("Invalid header name: {$name}");
        }
    }

    /** @return list<string> */
    public static function normalizeHeaderValues(mixed $value): array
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

    /**
     * @param array<string,mixed> $files
     * @return array<string,mixed>
     */
    public static function normalizeUploadedFiles(array $files): array
    {
        $normalized = [];

        foreach ($files as $key => $spec) {
            if (!is_array($spec)) {
                continue;
            }
            if (isset($spec['tmp_name']) && is_string($spec['tmp_name'])) {
                $normalized[$key] = new UploadedFile(
                    $spec['tmp_name'],
                    isset($spec['size']) ? (int) $spec['size'] : null,
                    isset($spec['error']) ? (int) $spec['error'] : UPLOAD_ERR_OK,
                    isset($spec['name']) ? (string) $spec['name'] : null,
                    isset($spec['type']) ? (string) $spec['type'] : null,
                );
            } else {
                $normalized[$key] = self::normalizeUploadedFiles($spec);
            }
        }

        return $normalized;
    }
}
