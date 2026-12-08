<?php
declare(strict_types=1);

namespace NeoFramework\OAuth\Providers;

use NeoFramework\OAuth\OAuthUser;

/** Provider OAuth2 para Discord. */
final class DiscordProvider extends AbstractOAuthProvider
{
    public function name(): string
    {
        return 'discord';
    }

    protected function authorizationUrl(): string
    {
        return 'https://discord.com/oauth2/authorize';
    }

    protected function tokenUrl(): string
    {
        return 'https://discord.com/api/oauth2/token';
    }

    protected function userInfoUrl(): string
    {
        return 'https://discord.com/api/users/@me';
    }

    protected function defaultScopes(): array
    {
        return ['identify', 'email'];
    }

    protected function usesNonce(): bool
    {
        return false;
    }

    protected function mapUser(array $raw, array $tokens, array $idTokenClaims): OAuthUser
    {
        $id = $this->requireStringId($raw['id'] ?? null);
        $avatarRaw = $this->nullableString($raw['avatar'] ?? null);
        $avatar = null;

        if ($avatarRaw !== null) {
            if (str_starts_with($avatarRaw, 'https://') || str_starts_with($avatarRaw, 'http://')) {
                $avatar = $avatarRaw;
            } else {
                $extension = str_starts_with($avatarRaw, 'a_') ? 'gif' : 'png';
                $avatar = sprintf('https://cdn.discordapp.com/avatars/%s/%s.%s', $id, $avatarRaw, $extension);
            }
        }

        $username = $this->nullableString($raw['username'] ?? null);

        return new OAuthUser(
            id: $id,
            email: $this->nullableString($raw['email'] ?? null),
            name: $this->nullableString($raw['global_name'] ?? null) ?? $username,
            nickname: $username,
            avatar: $avatar,
            emailVerified: $this->toBool($raw['verified'] ?? false),
            accessToken: $this->nullableString($tokens['access_token'] ?? null) ?? '',
            refreshToken: $this->nullableString($tokens['refresh_token'] ?? null),
            expiresIn: $this->nullableInt($tokens['expires_in'] ?? null),
            idToken: $this->nullableString($tokens['id_token'] ?? null),
            raw: $raw,
        );
    }
}
