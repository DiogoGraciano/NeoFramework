<?php
declare(strict_types=1);

namespace NeoFramework\OAuth;

/** Perfil de usuário normalizado retornado após o callback OAuth2/OIDC. */
final readonly class OAuthUser
{
    /**
     * @param array<string, mixed> $raw
     */
    public function __construct(
        public string $id,
        public ?string $email,
        public ?string $name,
        public ?string $nickname,
        public ?string $avatar,
        public bool $emailVerified,
        #[\SensitiveParameter] public string $accessToken,
        #[\SensitiveParameter] public ?string $refreshToken = null,
        public ?int $expiresIn = null,
        #[\SensitiveParameter] public ?string $idToken = null,
        public array $raw = [],
    ) {
    }
}
