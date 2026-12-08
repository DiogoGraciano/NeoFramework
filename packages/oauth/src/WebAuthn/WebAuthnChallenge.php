<?php
declare(strict_types=1);

namespace NeoFramework\OAuth\WebAuthn;

/** Desafio temporário emitido para cerimônias de registro ou autenticação WebAuthn. */
final readonly class WebAuthnChallenge
{
    /**
     * @param array<string, mixed> $options
     */
    public function __construct(
        public string $challenge,
        public string $rpId,
        public string $origin,
        public ?string $userId,
        public int $expiresAt,
        public array $options = [],
    ) {
    }
}
