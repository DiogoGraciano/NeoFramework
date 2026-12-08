<?php
declare(strict_types=1);

namespace NeoFramework\OAuth\Providers;

use NeoFramework\OAuth\OAuthUser;

/** Provider OAuth2 para GitHub com fallback para /user/emails quando email for nulo. */
final class GitHubProvider extends AbstractOAuthProvider
{
    public function name(): string
    {
        return 'github';
    }

    protected function authorizationUrl(): string
    {
        return 'https://github.com/login/oauth/authorize';
    }

    protected function tokenUrl(): string
    {
        return 'https://github.com/login/oauth/access_token';
    }

    protected function userInfoUrl(): string
    {
        return 'https://api.github.com/user';
    }

    protected function defaultScopes(): array
    {
        return ['read:user', 'user:email'];
    }

    protected function usesNonce(): bool
    {
        return false;
    }

    protected function userInfoHeaders(#[\SensitiveParameter] string $accessToken): array
    {
        return [
            'Authorization' => 'Bearer ' . $accessToken,
            'Accept' => 'application/vnd.github+json',
            'User-Agent' => 'NeoFramework-OAuth',
        ];
    }

    protected function fetchUserProfile(
        #[\SensitiveParameter] string $accessToken,
        array $tokens,
        array $idClaims,
    ): array {
        $profile = parent::fetchUserProfile($accessToken, $tokens, $idClaims);

        if ($this->nullableString($profile['email'] ?? null) === null) {
            $emails = $this->sendJsonGet('https://api.github.com/user/emails', $this->userInfoHeaders($accessToken));
            $selected = $this->pickBestEmail($emails);

            if ($selected !== null) {
                $profile['email'] = $selected['email'];
                $profile['email_verified'] = $selected['verified'];
            }
        }

        return $profile;
    }

    protected function mapUser(array $raw, array $tokens, array $idTokenClaims): OAuthUser
    {
        return new OAuthUser(
            id: $this->requireStringId($raw['id'] ?? null),
            email: $this->nullableString($raw['email'] ?? null),
            name: $this->nullableString($raw['name'] ?? null),
            nickname: $this->nullableString($raw['login'] ?? null),
            avatar: $this->nullableString($raw['avatar_url'] ?? null),
            emailVerified: $this->toBool($raw['email_verified'] ?? false),
            accessToken: $this->nullableString($tokens['access_token'] ?? null) ?? '',
            refreshToken: $this->nullableString($tokens['refresh_token'] ?? null),
            expiresIn: $this->nullableInt($tokens['expires_in'] ?? null),
            idToken: $this->nullableString($tokens['id_token'] ?? null),
            raw: $raw,
        );
    }

    /**
     * @param array<mixed> $emails
     *
     * @return array{email: string, verified: bool}|null
     */
    private function pickBestEmail(array $emails): ?array
    {
        $fallback = null;

        foreach ($emails as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $email = $this->nullableString($entry['email'] ?? null);
            if ($email === null) {
                continue;
            }

            $primary = $this->toBool($entry['primary'] ?? false);
            $verified = $this->toBool($entry['verified'] ?? false);

            if ($primary && $verified) {
                return ['email' => $email, 'verified' => true];
            }

            if ($primary && $fallback === null) {
                $fallback = ['email' => $email, 'verified' => $verified];
            } elseif ($verified && $fallback === null) {
                $fallback = ['email' => $email, 'verified' => true];
            } elseif ($fallback === null) {
                $fallback = ['email' => $email, 'verified' => $verified];
            }
        }

        return $fallback;
    }
}
