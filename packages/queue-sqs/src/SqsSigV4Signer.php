<?php
declare(strict_types=1);

namespace NeoFramework\QueueSqs;

use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Uri;
use InvalidArgumentException;
use NeoFramework\Core\RateLimit\ClockInterface;
use NeoFramework\Core\RateLimit\SystemClock;

/**
 * Assinador nativo AWS Signature Version 4 (HMAC-SHA256) para requisições JSON 1.0 do serviço `sqs`.
 */
final class SqsSigV4Signer
{
    public const string CONTENT_TYPE = 'application/x-amz-json-1.0';
    public const string SERVICE = 'sqs';

    public function __construct(
        private readonly SqsConfig $config,
        private readonly ClockInterface $clock = new SystemClock(),
    ) {}

    /**
     * Calcula os headers assinados (SigV4) para uma requisição POST ao SQS.
     *
     * @return array<string, string>
     */
    public function sign(string $url, string $target, string $payload = ''): array
    {
        $uri = new Uri($url);
        $host = strtolower(trim($uri->getHost()));

        if ($host === '') {
            throw new InvalidArgumentException('Signed SQS URL must contain a valid host.');
        }

        $target = trim($target);
        if ($target === '') {
            throw new InvalidArgumentException('SQS X-Amz-Target must not be empty.');
        }

        if ($uri->getPort() !== null) {
            $host .= ':' . $uri->getPort();
        }

        $now = $this->clock->now();
        $amzDate = gmdate('Ymd\THis\Z', $now);
        $dateStamp = gmdate('Ymd', $now);
        $payloadHash = hash('sha256', $payload);

        $headersToSign = [
            'content-type' => self::CONTENT_TYPE,
            'host' => $host,
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date' => $amzDate,
            'x-amz-target' => $target,
        ];

        if ($this->config->sessionToken !== null) {
            $headersToSign['x-amz-security-token'] = $this->config->sessionToken;
        }

        ksort($headersToSign, SORT_STRING);

        $canonicalHeaders = '';
        foreach ($headersToSign as $name => $value) {
            $normalized = preg_replace('/\s+/', ' ', trim($value)) ?? trim($value);
            $canonicalHeaders .= $name . ':' . $normalized . "\n";
        }

        $signedHeaders = implode(';', array_keys($headersToSign));

        $canonicalRequest = implode("\n", [
            'POST',
            self::canonicalUri($uri->getPath()),
            self::canonicalQueryString($uri->getQuery()),
            $canonicalHeaders,
            $signedHeaders,
            $payloadHash,
        ]);

        $credentialScope = sprintf('%s/%s/%s/aws4_request', $dateStamp, $this->config->region, self::SERVICE);
        $stringToSign = implode("\n", [
            'AWS4-HMAC-SHA256',
            $amzDate,
            $credentialScope,
            hash('sha256', $canonicalRequest),
        ]);

        $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $this->config->secretAccessKey, true);
        $kRegion = hash_hmac('sha256', $this->config->region, $kDate, true);
        $kService = hash_hmac('sha256', self::SERVICE, $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        $headers = [
            'Content-Type' => self::CONTENT_TYPE,
            'X-Amz-Target' => $target,
            'X-Amz-Date' => $amzDate,
            'X-Amz-Content-Sha256' => $payloadHash,
            'Authorization' => sprintf(
                'AWS4-HMAC-SHA256 Credential=%s/%s, SignedHeaders=%s, Signature=%s',
                $this->config->accessKeyId,
                $credentialScope,
                $signedHeaders,
                $signature,
            ),
        ];

        if ($this->config->sessionToken !== null) {
            $headers['X-Amz-Security-Token'] = $this->config->sessionToken;
        }

        return $headers;
    }

    /**
     * Constrói um Request PSR-7 POST já assinado com os headers SigV4 do SQS.
     */
    public function signRequest(string $url, string $target, string $payload = ''): Request
    {
        return new Request('POST', $url, $this->sign($url, $target, $payload), $payload);
    }

    private static function canonicalUri(string $path): string
    {
        if ($path === '' || $path === '/') {
            return '/';
        }

        $segments = array_map(
            static fn (string $segment): string => rawurlencode(rawurldecode($segment)),
            explode('/', $path),
        );

        return implode('/', $segments);
    }

    private static function canonicalQueryString(string $query): string
    {
        if ($query === '') {
            return '';
        }

        $pairs = [];
        foreach (explode('&', $query) as $part) {
            if ($part === '') {
                continue;
            }

            $eqPos = strpos($part, '=');
            if ($eqPos === false) {
                $key = rawurlencode(rawurldecode($part));
                $value = '';
            } else {
                $key = rawurlencode(rawurldecode(substr($part, 0, $eqPos)));
                $value = rawurlencode(rawurldecode(substr($part, $eqPos + 1)));
            }

            $pairs[] = [$key, $value];
        }

        usort($pairs, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return implode('&', array_map(
            static fn (array $pair): string => $pair[0] . '=' . $pair[1],
            $pairs,
        ));
    }
}
