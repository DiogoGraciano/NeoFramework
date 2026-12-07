<?php
declare(strict_types=1);

namespace NeoFramework\Core\Auth;

final readonly class JwtToken
{
    /**
     * @param array<string, mixed> $header
     * @param array<string, mixed> $claims
     */
    public function __construct(
        public array $header,
        public array $claims,
    ) {
    }

    public function subject(): ?string
    {
        $sub = $this->claims['sub'] ?? null;

        return is_string($sub) && $sub !== '' ? $sub : null;
    }

    public function issuer(): ?string
    {
        $iss = $this->claims['iss'] ?? null;

        return is_string($iss) && $iss !== '' ? $iss : null;
    }

    public function id(): ?string
    {
        $jti = $this->claims['jti'] ?? null;

        return is_string($jti) && $jti !== '' ? $jti : null;
    }

    /** @return list<string> */
    public function audience(): array
    {
        $aud = $this->claims['aud'] ?? null;
        if (is_string($aud) && $aud !== '') {
            return [$aud];
        }
        if (is_array($aud)) {
            return array_values(array_filter($aud, static fn (mixed $v): bool => is_string($v) && $v !== ''));
        }

        return [];
    }

    /** @return list<string> */
    public function scopes(): array
    {
        $scopes = $this->claims['scopes'] ?? ($this->claims['scope'] ?? []);
        if (is_string($scopes)) {
            $parts = preg_split('/\s+/', trim($scopes)) ?: [];

            return array_values(array_filter($parts, static fn (string $v): bool => $v !== ''));
        }
        if (is_array($scopes)) {
            return array_values(array_filter($scopes, static fn (mixed $v): bool => is_string($v) && $v !== ''));
        }

        return [];
    }

    /** @return list<string> */
    public function roles(): array
    {
        $roles = $this->claims['roles'] ?? [];
        if (!is_array($roles)) {
            return [];
        }

        return array_values(array_filter($roles, static fn (mixed $v): bool => is_string($v) && $v !== ''));
    }

    public function expiresAt(): ?\DateTimeImmutable
    {
        $exp = $this->claims['exp'] ?? null;

        return is_int($exp) || is_float($exp) ? (new \DateTimeImmutable())->setTimestamp((int) $exp) : null;
    }

    public function issuedAt(): ?\DateTimeImmutable
    {
        $iat = $this->claims['iat'] ?? null;

        return is_int($iat) || is_float($iat) ? (new \DateTimeImmutable())->setTimestamp((int) $iat) : null;
    }

    public function claim(string $name, mixed $default = null): mixed
    {
        return $this->claims[$name] ?? $default;
    }
}
