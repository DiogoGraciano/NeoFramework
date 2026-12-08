<?php
declare(strict_types=1);

namespace NeoFramework\OAuth\Providers;

use NeoFramework\OAuth\Exceptions\OAuthException;
use NeoFramework\OAuth\OAuthUser;

/** Provider Sign in with Apple com extração de claims sub/email diretamente do id_token JWT. */
final class AppleProvider extends AbstractOAuthProvider
{
    public function name(): string
    {
        return 'apple';
    }

    protected function authorizationUrl(): string
    {
        return 'https://appleid.apple.com/auth/authorize';
    }

    protected function tokenUrl(): string
    {
        return 'https://appleid.apple.com/auth/token';
    }

    protected function userInfoUrl(): ?string
    {
        return null;
    }

    protected function defaultScopes(): array
    {
        return ['openid', 'name', 'email'];
    }

    protected function usesNonce(): bool
    {
        return true;
    }

    protected function fetchUserProfile(
        #[\SensitiveParameter] string $accessToken,
        array $tokens,
        array $idClaims,
    ): array {
        if ($idClaims === []) {
            throw new OAuthException('Apple token response did not include an id_token.');
        }

        return $idClaims;
    }

    protected function mapUser(array $raw, array $tokens, array $idTokenClaims): OAuthUser
    {
        return new OAuthUser(
            id: $this->requireStringId($raw['sub'] ?? null),
            email: $this->nullableString($raw['email'] ?? null),
            name: $this->nullableString($raw['name'] ?? null),
            nickname: null,
            avatar: null,
            emailVerified: $this->toBool($raw['email_verified'] ?? false),
            accessToken: $this->nullableString($tokens['access_token'] ?? null) ?? '',
            refreshToken: $this->nullableString($tokens['refresh_token'] ?? null),
            expiresIn: $this->nullableInt($tokens['expires_in'] ?? null),
            idToken: $this->nullableString($tokens['id_token'] ?? null),
            raw: $raw,
        );
    }
}
