<?php
declare(strict_types=1);

namespace NeoFramework\OAuth;

/** Contrato comum para providers OAuth2 e OpenID Connect. */
interface OAuthProviderInterface
{
    public function name(): string;

    /**
     * @param array<string, mixed> $extraParams
     */
    public function authorizationRequest(array $extraParams = []): OAuthAuthorizationRequest;

    public function userFromCallback(
        string $code,
        string $state,
        ?string $expectedStateToken = null,
    ): OAuthUser;

    /**
     * @return array<string, mixed>
     */
    public function refreshToken(#[\SensitiveParameter] string $refreshToken): array;
}
