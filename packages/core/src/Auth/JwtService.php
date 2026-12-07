<?php
declare(strict_types=1);

namespace NeoFramework\Core\Auth;

use NeoFramework\Core\RateLimit\ClockInterface;
use NeoFramework\Core\RateLimit\SystemClock;

/**
 * Pure-PHP HMAC JWT signer/verifier (HS256, HS384, HS512).
 *
 * Enforces an explicit algorithm allowlist (preventing alg=none and key-confusion
 * attacks), constant-time signature verification, and standard temporal claims.
 */
final readonly class JwtService
{
    private const ALGORITHMS = [
        'HS256' => 'sha256',
        'HS384' => 'sha384',
        'HS512' => 'sha512',
    ];

    private ClockInterface $clock;

    public function __construct(
        #[\SensitiveParameter] private string $secret,
        private string $algorithm = 'HS256',
        private ?string $issuer = null,
        private ?string $audience = null,
        private int $leewaySeconds = 0,
        ?ClockInterface $clock = null,
    ) {
        if (strlen($secret) < 32) {
            throw new \InvalidArgumentException('JWT secret must be at least 32 bytes long.');
        }
        if (!isset(self::ALGORITHMS[$algorithm])) {
            throw new \InvalidArgumentException("Unsupported JWT algorithm '{$algorithm}'. Allowed: HS256, HS384, HS512.");
        }
        if ($leewaySeconds < 0) {
            throw new \InvalidArgumentException('JWT leeway must be a non-negative integer.');
        }

        $this->clock = $clock ?? new SystemClock();
    }

    /**
     * @param list<string>         $scopes
     * @param array<string, mixed> $claims
     */
    public function encode(
        string $subject,
        int $ttlSeconds = 3600,
        array $scopes = [],
        array $claims = [],
        ?string $jti = null,
    ): string {
        if ($subject === '') {
            throw new \InvalidArgumentException('JWT subject cannot be empty.');
        }
        if ($ttlSeconds < 1) {
            throw new \InvalidArgumentException('JWT TTL must be at least 1 second.');
        }

        $now = $this->clock->now();
        $header = ['typ' => 'JWT', 'alg' => $this->algorithm];

        $payload = $claims;
        $payload['sub'] = $subject;
        $payload['iat'] = $now;
        $payload['nbf'] = $claims['nbf'] ?? $now;
        $payload['exp'] = $now + $ttlSeconds;
        $payload['jti'] = $jti ?? bin2hex(random_bytes(16));

        if ($this->issuer !== null) {
            $payload['iss'] = $this->issuer;
        }
        if ($this->audience !== null && !isset($payload['aud'])) {
            $payload['aud'] = $this->audience;
        }
        if ($scopes !== []) {
            $payload['scopes'] = array_values($scopes);
        }

        try {
            $headerSegment = self::base64UrlEncode(json_encode($header, JSON_THROW_ON_ERROR));
            $payloadSegment = self::base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));
        } catch (\JsonException $e) {
            throw new JwtException('Failed to encode JWT payload: ' . $e->getMessage(), 0, $e);
        }

        $signingInput = $headerSegment . '.' . $payloadSegment;
        $signature = self::base64UrlEncode(
            hash_hmac(self::ALGORITHMS[$this->algorithm], $signingInput, $this->secret, true)
        );

        return $signingInput . '.' . $signature;
    }

    public function decode(string $jwt): JwtToken
    {
        $segments = explode('.', $jwt);
        if (count($segments) !== 3 || $segments[0] === '' || $segments[1] === '' || $segments[2] === '') {
            throw new JwtException('Malformed JWT structure.');
        }

        [$headerSegment, $payloadSegment, $signatureSegment] = $segments;

        $header = $this->decodeJsonSegment($headerSegment, 'header');
        $alg = $header['alg'] ?? null;
        if (!is_string($alg) || !hash_equals($this->algorithm, $alg)) {
            throw new JwtException('Invalid or mismatched JWT algorithm.');
        }

        $expectedSignature = hash_hmac(
            self::ALGORITHMS[$this->algorithm],
            $headerSegment . '.' . $payloadSegment,
            $this->secret,
            true
        );
        $providedSignature = self::base64UrlDecode($signatureSegment);
        if ($providedSignature === null || !hash_equals($expectedSignature, $providedSignature)) {
            throw new JwtException('Invalid JWT signature.');
        }

        $claims = $this->decodeJsonSegment($payloadSegment, 'payload');
        $this->validateClaims($claims);

        return new JwtToken($header, $claims);
    }

    public function now(): int
    {
        return $this->clock->now();
    }

    /** @return array<string, mixed> */
    private function decodeJsonSegment(string $segment, string $label): array
    {
        $raw = self::base64UrlDecode($segment);
        if ($raw === null) {
            throw new JwtException("Invalid base64url encoding in JWT {$label}.");
        }

        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new JwtException("Invalid JSON in JWT {$label}.", 0, $e);
        }

        if (!is_array($decoded)) {
            throw new JwtException("JWT {$label} must be a JSON object.");
        }

        return $decoded;
    }

    /** @param array<string, mixed> $claims */
    private function validateClaims(array $claims): void
    {
        $now = $this->clock->now();

        $sub = $claims['sub'] ?? null;
        if (!is_string($sub) || $sub === '') {
            throw new JwtException('JWT missing valid subject (sub) claim.');
        }

        $exp = $claims['exp'] ?? null;
        if (!is_int($exp) && !is_float($exp)) {
            throw new JwtException('JWT missing valid expiration (exp) claim.');
        }
        if ($now - $this->leewaySeconds >= (int) $exp) {
            throw new JwtException('JWT has expired.');
        }

        if (array_key_exists('nbf', $claims)) {
            $nbf = $claims['nbf'];
            if (!is_int($nbf) && !is_float($nbf)) {
                throw new JwtException('JWT has invalid not-before (nbf) claim.');
            }
            if ($now + $this->leewaySeconds < (int) $nbf) {
                throw new JwtException('JWT is not yet valid (nbf).');
            }
        }

        if (array_key_exists('iat', $claims)) {
            $iat = $claims['iat'];
            if (!is_int($iat) && !is_float($iat)) {
                throw new JwtException('JWT has invalid issued-at (iat) claim.');
            }
            if ($now + $this->leewaySeconds < (int) $iat) {
                throw new JwtException('JWT issued-at (iat) is in the future.');
            }
        }

        if ($this->issuer !== null) {
            $iss = $claims['iss'] ?? null;
            if (!is_string($iss) || !hash_equals($this->issuer, $iss)) {
                throw new JwtException('JWT issuer (iss) mismatch.');
            }
        }

        if ($this->audience !== null) {
            $aud = $claims['aud'] ?? null;
            $matched = false;
            if (is_string($aud)) {
                $matched = hash_equals($this->audience, $aud);
            } elseif (is_array($aud)) {
                foreach ($aud as $item) {
                    if (is_string($item) && hash_equals($this->audience, $item)) {
                        $matched = true;
                        break;
                    }
                }
            }
            if (!$matched) {
                throw new JwtException('JWT audience (aud) mismatch.');
            }
        }
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $data): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/D', $data) !== 1) {
            return null;
        }
        $remainder = strlen($data) % 4;
        if ($remainder === 1) {
            return null;
        }
        $padded = $remainder === 0 ? $data : $data . str_repeat('=', 4 - $remainder);
        $decoded = base64_decode(strtr($padded, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
