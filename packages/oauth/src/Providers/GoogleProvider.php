<?php
declare(strict_types=1);

namespace NeoFramework\OAuth\Providers;

use NeoFramework\OAuth\OAuthUser;

/** Provider OAuth2/OIDC para Google. */
final class GoogleProvider extends AbstractOAuthProvider
{
    public function name(): string
    {
        return 'google';
    }

    protected function authorizationUrl(): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth';
    }

    protected function tokenUrl(): string
    {
        return 'https://oauth2.googleapis.com/token';
    }

    protected function userInfoUrl(): string
    {
        return 'https://openidconnect.googleapis.com/v1/userinfo';
    }

    protected function defaultScopes(): array
    {
        return ['openid', 'email', 'profile'];
    }

    protected function mapUser(array $raw, array $tokens, array $idTokenClaims): OAuthUser
    {
        return new OAuthUser(
            id: $this->requireStringId($raw['sub'] ?? $raw['id'] ?? $idTokenClaims['sub'] ?? null),
            email: $this->nullableString($raw['email'] ?? $idTokenClaims['email'] ?? null),
            name: $this->nullableString($raw['name'] ?? null),
            nickname: $this->nullableString($raw['given_name'] ?? null),
            avatar: $this->nullableString($raw['picture'] ?? null),
            emailVerified: $this->toBool($raw['email_verified'] ?? $raw['verified_email'] ?? $idTokenClaims['email_verified'] ?? false),
            accessToken: $this->nullableString($tokens['access_token'] ?? null) ?? '',
            refreshToken: $this->nullableString($tokens['refresh_token'] ?? null),
            expiresIn: $this->nullableInt($tokens['expires_in'] ?? null),
            idToken: $this->nullableString($tokens['id_token'] ?? null),
            raw: $raw,
        );
    }
}
