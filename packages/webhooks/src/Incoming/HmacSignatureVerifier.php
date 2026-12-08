<?php
declare(strict_types=1);

namespace NeoFramework\Webhooks\Incoming;

use InvalidArgumentException;
use NeoFramework\Core\RateLimit\ClockInterface;
use NeoFramework\Core\RateLimit\SystemClock;
use NeoFramework\Webhooks\Exceptions\InvalidSignatureException;
use Psr\Http\Message\ServerRequestInterface;
use SensitiveParameter;

final readonly class HmacSignatureVerifier implements SignatureVerifierInterface
{
    public const string FORMAT_HEX = 'hex';
    public const string FORMAT_TIMESTAMP_V1 = 'timestamp_v1';

    /** @var list<string> */
    private const array SUPPORTED_ALGORITHMS = ['sha256', 'sha512'];

    public function __construct(
        private string $header = 'X-Webhook-Signature',
        private string $format = self::FORMAT_TIMESTAMP_V1,
        private string $algorithm = 'sha256',
        private string $prefix = '',
        private ?int $toleranceSeconds = 300,
        private ClockInterface $clock = new SystemClock(),
        private ?string $timestampHeader = null,
    ) {
        if ($this->header === '') {
            throw new InvalidArgumentException('Signature header name cannot be empty.');
        }

        if (!in_array($this->format, [self::FORMAT_HEX, self::FORMAT_TIMESTAMP_V1], true)) {
            throw new InvalidArgumentException("Unsupported signature format: '{$this->format}'.");
        }

        if (!in_array($this->algorithm, self::SUPPORTED_ALGORITHMS, true)) {
            throw new InvalidArgumentException("Unsupported HMAC algorithm: '{$this->algorithm}'.");
        }

        if ($this->toleranceSeconds !== null && $this->toleranceSeconds < 0) {
            throw new InvalidArgumentException('Timestamp tolerance cannot be negative.');
        }

        if ($this->timestampHeader === '') {
            throw new InvalidArgumentException('Timestamp header name cannot be empty.');
        }
    }

    public static function generic(
        string $header = 'X-Webhook-Signature',
        int $toleranceSeconds = 300,
        ?ClockInterface $clock = null,
    ): self {
        return new self(
            header: $header,
            format: self::FORMAT_TIMESTAMP_V1,
            algorithm: 'sha256',
            prefix: '',
            toleranceSeconds: $toleranceSeconds,
            clock: $clock ?? new SystemClock(),
        );
    }

    public static function github(): self
    {
        return new self(
            header: 'X-Hub-Signature-256',
            format: self::FORMAT_HEX,
            algorithm: 'sha256',
            prefix: 'sha256=',
            toleranceSeconds: null,
        );
    }

    public static function stripe(int $toleranceSeconds = 300, ?ClockInterface $clock = null): self
    {
        return new self(
            header: 'Stripe-Signature',
            format: self::FORMAT_TIMESTAMP_V1,
            algorithm: 'sha256',
            prefix: '',
            toleranceSeconds: $toleranceSeconds,
            clock: $clock ?? new SystemClock(),
        );
    }

    public function verify(ServerRequestInterface $request, string $rawBody, #[SensitiveParameter] string $secret): void
    {
        if ($secret === '') {
            throw new InvalidSignatureException('Webhook signing secret cannot be empty.');
        }

        $headerValue = trim($request->getHeaderLine($this->header));
        if ($headerValue === '') {
            throw new InvalidSignatureException("Missing webhook signature header '{$this->header}'.");
        }

        if ($this->format === self::FORMAT_TIMESTAMP_V1) {
            $this->verifyTimestampV1($headerValue, $rawBody, $secret);

            return;
        }

        $this->verifyHex($request, $headerValue, $rawBody, $secret);
    }

    private function verifyTimestampV1(string $headerValue, string $rawBody, #[SensitiveParameter] string $secret): void
    {
        [$timestamp, $signatures] = $this->parseTimestampV1Header($headerValue);
        $this->assertWithinTolerance($timestamp);

        $expected = $this->prefix . hash_hmac($this->algorithm, $timestamp . '.' . $rawBody, $secret);

        $matched = false;
        foreach ($signatures as $candidate) {
            if (hash_equals($expected, $candidate)) {
                $matched = true;
            }
        }

        if (!$matched) {
            throw new InvalidSignatureException('Invalid webhook signature.');
        }
    }

    private function verifyHex(
        ServerRequestInterface $request,
        string $headerValue,
        string $rawBody,
        #[SensitiveParameter] string $secret,
    ): void {
        $signedPayload = $rawBody;

        if ($this->timestampHeader !== null) {
            $timestampRaw = trim($request->getHeaderLine($this->timestampHeader));
            if ($timestampRaw === '' || preg_match('/^\d+$/', $timestampRaw) !== 1) {
                throw new InvalidSignatureException("Missing or invalid webhook timestamp header '{$this->timestampHeader}'.");
            }

            $timestamp = (int) $timestampRaw;
            $this->assertWithinTolerance($timestamp);
            $signedPayload = $timestamp . '.' . $rawBody;
        }

        $expected = $this->prefix . hash_hmac($this->algorithm, $signedPayload, $secret);

        if (!hash_equals($expected, $headerValue)) {
            throw new InvalidSignatureException('Invalid webhook signature.');
        }
    }

    /**
     * @return array{0: int, 1: list<string>}
     */
    private function parseTimestampV1Header(string $headerValue): array
    {
        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $headerValue) as $part) {
            $trimmed = trim($part);
            if ($trimmed === '' || !str_contains($trimmed, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $trimmed, 2);
            $key = trim($key);
            $value = trim($value);

            if ($key === 't') {
                if ($timestamp !== null || preg_match('/^\d+$/', $value) !== 1) {
                    throw new InvalidSignatureException('Malformed timestamp in webhook signature header.');
                }
                $timestamp = (int) $value;
            } elseif ($key === 'v1' && $value !== '') {
                $signatures[] = $value;
            }
        }

        if ($timestamp === null || $signatures === []) {
            throw new InvalidSignatureException('Malformed webhook signature header; expected t=<timestamp>,v1=<signature>.');
        }

        return [$timestamp, $signatures];
    }

    private function assertWithinTolerance(int $timestamp): void
    {
        if ($this->toleranceSeconds === null) {
            return;
        }

        if (abs($this->clock->now() - $timestamp) > $this->toleranceSeconds) {
            throw new InvalidSignatureException('Webhook signature timestamp is outside the allowed tolerance window.');
        }
    }
}
