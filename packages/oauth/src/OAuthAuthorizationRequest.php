<?php
declare(strict_types=1);

namespace NeoFramework\OAuth;

/** Dados da requisição de autorização OAuth2/OIDC gerada pelo provider. */
final readonly class OAuthAuthorizationRequest
{
    public function __construct(
        public string $url,
        public string $state,
        #[\SensitiveParameter] public ?string $codeVerifier = null,
        public ?string $nonce = null,
    ) {
    }
}
