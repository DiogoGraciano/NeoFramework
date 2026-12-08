<?php
declare(strict_types=1);

namespace NeoFramework\MailerTransports;

use GuzzleHttp\Psr7\Uri;
use InvalidArgumentException;
use NeoFramework\Core\RateLimit\ClockInterface;
use NeoFramework\Core\RateLimit\SystemClock;
use SensitiveParameter;

/**
 * Assinador nativo AWS Signature Version 4 (HMAC-SHA256) sem dependência do AWS SDK.
 */
final class AwsSigV4Signer
{
    private readonly string $accessKeyId;
    private readonly string $secretAccessKey;
    private readonly string $region;
    private readonly string $service;
    private readonly ?string $sessionToken;

    public function __construct(
        #[SensitiveParameter] string $accessKeyId,
        #[SensitiveParameter] string $secretAccessKey,
        string $region,
        string $service = 'ses',
        #[SensitiveParameter] ?string $sessionToken = null,
        private readonly ClockInterface $clock = new SystemClock(),
    ) {
        $accessKeyId = trim($accessKeyId);
        $secretAccessKey = trim($secretAccessKey);
        $region = trim($region);
        $service = trim($service);
        $sessionToken = $sessionToken !== null ? trim($sessionToken) : null;

        if ($accessKeyId === '') {
            throw new InvalidArgumentException('AWS access key ID must not be empty.');
        }

        if ($secretAccessKey === '') {
            throw new InvalidArgumentException('AWS secret access key must not be empty.');
        }

        if ($region === '') {
            throw new InvalidArgumentException('AWS region must not be empty.');
        }

        if ($service === '') {
            throw new InvalidArgumentException('AWS service name must not be empty.');
        }

        $this->accessKeyId = $accessKeyId;
        $this->secretAccessKey = $secretAccessKey;
        $this->region = $region;
        $this->service = $service;
        $this->sessionToken = $sessionToken !== '' ? $sessionToken : null;
    }

    /**
     * Assina a requisição HTTP e retorna os headers de autenticação SigV4.
     *
     * @return array<string,string>
     */
    public function sign(string $method, string $url, string $payload = ''): array
    {
        $uri = new Uri($url);
        $host = strtolower(trim($uri->getHost()));

        if ($host === '') {
            throw new InvalidArgumentException('Signed URL must contain a valid host.');
        }

        if ($uri->getPort() !== null) {
            $host .= ':' . $uri->getPort();
        }

        $now = $this->clock->now();
        $amzDate = gmdate('Ymd\THis\Z', $now);
        $dateStamp = gmdate('Ymd', $now);
        $payloadHash = hash('sha256', $payload);

        $headersToSign = [
            'host' => $host,
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date' => $amzDate,
        ];

        if ($this->sessionToken !== null) {
            $headersToSign['x-amz-security-token'] = $this->sessionToken;
        }

        ksort($headersToSign, SORT_STRING);

        $canonicalHeaders = '';
        foreach ($headersToSign as $name => $value) {
            $normalized = preg_replace('/\s+/', ' ', trim($value)) ?? trim($value);
            $canonicalHeaders .= $name . ':' . $normalized . "\n";
        }

        $signedHeaders = implode(';', array_keys($headersToSign));

        $canonicalRequest = implode("\n", [
            strtoupper(trim($method)),
            self::canonicalUri($uri->getPath()),
            self::canonicalQueryString($uri->getQuery()),
            $canonicalHeaders,
            $signedHeaders,
            $payloadHash,
        ]);

        $credentialScope = sprintf('%s/%s/%s/aws4_request', $dateStamp, $this->region, $this->service);
        $stringToSign = implode("\n", [
            'AWS4-HMAC-SHA256',
            $amzDate,
            $credentialScope,
            hash('sha256', $canonicalRequest),
        ]);

        $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $this->secretAccessKey, true);
        $kRegion = hash_hmac('sha256', $this->region, $kDate, true);
        $kService = hash_hmac('sha256', $this->service, $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        $headers = [
            'Authorization' => sprintf(
                'AWS4-HMAC-SHA256 Credential=%s/%s, SignedHeaders=%s, Signature=%s',
                $this->accessKeyId,
                $credentialScope,
                $signedHeaders,
                $signature,
            ),
            'X-Amz-Date' => $amzDate,
            'X-Amz-Content-Sha256' => $payloadHash,
        ];

        if ($this->sessionToken !== null) {
            $headers['X-Amz-Security-Token'] = $this->sessionToken;
        }

        return $headers;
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
