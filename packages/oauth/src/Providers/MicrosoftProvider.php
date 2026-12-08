<?php
declare(strict_types=1);

namespace NeoFramework\OAuth\Providers;

use InvalidArgumentException;
use NeoFramework\OAuth\OAuthConfig;
use NeoFramework\OAuth\OAuthUser;
use NeoFramework\OAuth\StateStoreInterface;
use Psr\Http\Client\ClientInterface;

/** Provider OAuth2/OIDC para Microsoft Entra ID com tenant configurável (padrão 'common'). */
final class MicrosoftProvider extends AbstractOAuthProvider
{
    private readonly string $tenant;

    public function __construct(
        OAuthConfig $config,
        ?ClientInterface $httpClient = null,
        ?StateStoreInterface $stateStore = null,
        ?string $tenant = null,
    ) {
        parent::__construct($config, $httpClient, $stateStore);

        $configuredTenant = $config->extra['tenant'] ?? null;
        $resolved = $tenant ?? (is_string($configuredTenant) && $configuredTenant !== '' ? $configuredTenant : 'common');
        if ($resolved === '') {
            throw new InvalidArgumentException('Microsoft tenant cannot be empty.');
        }

        $this->tenant = $resolved;
    }

    public function name(): string
    {
        return 'microsoft';
    }

    public function tenant(): string
    {
        return $this->tenant;
    }

    protected function authorizationUrl(): string
    {
        return sprintf('https://login.microsoftonline.com/%s/oauth2/v2.0/authorize', rawurlencode($this->tenant));
    }

    protected function tokenUrl(): string
    {
        return sprintf('https://login.microsoftonline.com/%s/oauth2/v2.0/token', rawurlencode($this->tenant));
    }

    protected function userInfoUrl(): string
    {
        return $this->nullableString($this->config->extra['userinfo_url'] ?? null)
            ?? 'https://graph.microsoft.com/oidc/userinfo';
    }

    protected function defaultScopes(): array
    {
        return ['openid', 'profile', 'email'];
    }

    protected function mapUser(array $raw, array $tokens, array $idTokenClaims): OAuthUser
    {
        $email = $this->nullableString(
            $raw['email']
                ?? $raw['mail']
                ?? $raw['userPrincipalName']
                ?? $idTokenClaims['email']
                ?? $idTokenClaims['preferred_username']
                ?? null
        );

        return new OAuthUser(
            id: $this->requireStringId($raw['sub'] ?? $raw['id'] ?? $idTokenClaims['sub'] ?? null),
            email: $email,
            name: $this->nullableString($raw['name'] ?? $raw['displayName'] ?? $idTokenClaims['name'] ?? null),
            nickname: $this->nullableString($raw['preferred_username'] ?? $raw['given_name'] ?? $raw['givenName'] ?? null),
            avatar: $this->nullableString($raw['picture'] ?? null),
            emailVerified: $this->toBool($raw['email_verified'] ?? $idTokenClaims['email_verified'] ?? false),
            accessToken: $this->nullableString($tokens['access_token'] ?? null) ?? '',
            refreshToken: $this->nullableString($tokens['refresh_token'] ?? null),
            expiresIn: $this->nullableInt($tokens['expires_in'] ?? null),
            idToken: $this->nullableString($tokens['id_token'] ?? null),
            raw: $raw,
        );
    }
}
