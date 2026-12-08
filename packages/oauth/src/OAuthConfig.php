<?php
declare(strict_types=1);

namespace NeoFramework\OAuth;

use InvalidArgumentException;

/** Configuração tipada de um cliente OAuth2/OIDC. */
final readonly class OAuthConfig
{
    /**
     * @param list<string>         $scopes
     * @param array<string, mixed> $extra
     */
    public function __construct(
        public string $clientId,
        #[\SensitiveParameter] public string $clientSecret,
        public string $redirectUri,
        public array $scopes = [],
        public bool $pkce = true,
        public array $extra = [],
    ) {
        if ($clientId === '') {
            throw new InvalidArgumentException('OAuth clientId cannot be empty.');
        }

        if ($redirectUri === '') {
            throw new InvalidArgumentException('OAuth redirectUri cannot be empty.');
        }
    }
}
