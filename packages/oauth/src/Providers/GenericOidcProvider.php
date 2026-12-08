<?php
declare(strict_types=1);

namespace NeoFramework\OAuth\Providers;

use NeoFramework\OAuth\Exceptions\OAuthException;
use NeoFramework\OAuth\OAuthConfig;
use NeoFramework\OAuth\OAuthUser;
use NeoFramework\OAuth\StateStoreInterface;
use Psr\Http\Client\ClientInterface;

/** Provider OIDC genérico com discovery `.well-known/openid-configuration` (com cache na instância) ou endpoints explícitos. */
final class GenericOidcProvider extends AbstractOAuthProvider
{
    private readonly string $providerName;

    /** @var array<string, mixed>|null */
    private ?array $discoveredMetadata = null;

    public function __construct(
        OAuthConfig $config,
        ?ClientInterface $httpClient = null,
        ?StateStoreInterface $stateStore = null,
        string $providerName = '',
    ) {
        parent::__construct($config, $httpClient, $stateStore);

        $configuredName = $this->nullableString($config->extra['name'] ?? null);
        $this->providerName = $providerName !== '' ? $providerName : ($configuredName ?? 'oidc');
    }

    public function name(): string
    {
        return $this->providerName;
    }

    protected function authorizationUrl(): string
    {
        return $this->resolveRequiredEndpoint('authorization_endpoint', ['authorizationEndpoint', 'authorize_url']);
    }

    protected function tokenUrl(): string
    {
        return $this->resolveRequiredEndpoint('token_endpoint', ['tokenEndpoint', 'token_url']);
    }

    protected function userInfoUrl(): ?string
    {
        $explicit = $this->explicitEndpoint(['userinfo_endpoint', 'userinfoEndpoint', 'userinfo_url']);
        if ($explicit !== null) {
            return $explicit;
        }

        if ($this->discoveredMetadata === null && $this->discoveryUrl() === null) {
            return null;
        }

        $metadata = $this->discoverMetadata();

        return $this->nullableString($metadata['userinfo_endpoint'] ?? null);
    }

    protected function defaultScopes(): array
    {
        return ['openid', 'profile', 'email'];
    }

    protected function fetchUserProfile(
        #[\SensitiveParameter] string $accessToken,
        array $tokens,
        array $idClaims,
    ): array {
        $userInfoUrl = $this->userInfoUrl();
        if ($userInfoUrl === null) {
            if ($idClaims === []) {
                throw new OAuthException('OIDC provider has neither a userinfo_endpoint nor id_token claims.');
            }

            return $idClaims;
        }

        $profile = parent::fetchUserProfile($accessToken, $tokens, $idClaims);

        return array_merge($idClaims, $profile);
    }

    protected function mapUser(array $raw, array $tokens, array $idTokenClaims): OAuthUser
    {
        return new OAuthUser(
            id: $this->requireStringId($raw['sub'] ?? $raw['id'] ?? $idTokenClaims['sub'] ?? null),
            email: $this->nullableString($raw['email'] ?? $idTokenClaims['email'] ?? null),
            name: $this->nullableString($raw['name'] ?? $idTokenClaims['name'] ?? null),
            nickname: $this->nullableString($raw['preferred_username'] ?? $raw['nickname'] ?? $raw['given_name'] ?? null),
            avatar: $this->nullableString($raw['picture'] ?? null),
            emailVerified: $this->toBool($raw['email_verified'] ?? $idTokenClaims['email_verified'] ?? false),
            accessToken: $this->nullableString($tokens['access_token'] ?? null) ?? '',
            refreshToken: $this->nullableString($tokens['refresh_token'] ?? null),
            expiresIn: $this->nullableInt($tokens['expires_in'] ?? null),
            idToken: $this->nullableString($tokens['id_token'] ?? null),
            raw: $raw,
        );
    }

    /**
     * @param list<string> $aliases
     */
    private function resolveRequiredEndpoint(string $metadataKey, array $aliases): string
    {
        $explicit = $this->explicitEndpoint([$metadataKey, ...$aliases]);
        if ($explicit !== null) {
            return $explicit;
        }

        $metadata = $this->discoverMetadata();
        $endpoint = $this->nullableString($metadata[$metadataKey] ?? null);
        if ($endpoint === null) {
            throw new OAuthException(sprintf('OIDC discovery metadata is missing "%s".', $metadataKey));
        }

        return $endpoint;
    }

    /**
     * @param list<string> $keys
     */
    private function explicitEndpoint(array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $this->nullableString($this->config->extra[$key] ?? null);
            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }

    private function discoveryUrl(): ?string
    {
        $explicit = $this->nullableString($this->config->extra['discovery_url'] ?? $this->config->extra['discoveryUrl'] ?? null);
        if ($explicit !== null) {
            return $explicit;
        }

        $issuer = $this->nullableString($this->config->extra['issuer'] ?? null);
        if ($issuer === null) {
            return null;
        }

        return rtrim($issuer, '/') . '/.well-known/openid-configuration';
    }

    /**
     * @return array<string, mixed>
     */
    private function discoverMetadata(): array
    {
        if ($this->discoveredMetadata !== null) {
            return $this->discoveredMetadata;
        }

        $url = $this->discoveryUrl();
        if ($url === null) {
            throw new OAuthException('GenericOidcProvider requires explicit endpoints or an issuer/discovery_url.');
        }

        $metadata = $this->sendJsonGet($url);
        $normalized = [];
        foreach ($metadata as $key => $value) {
            $normalized[(string) $key] = $value;
        }

        return $this->discoveredMetadata = $normalized;
    }
}
