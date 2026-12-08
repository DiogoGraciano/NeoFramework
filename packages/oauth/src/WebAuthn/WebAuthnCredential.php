<?php
declare(strict_types=1);

namespace NeoFramework\OAuth\WebAuthn;

/** Credencial Passkey/WebAuthn persistida para um usuário. */
final readonly class WebAuthnCredential
{
    public function __construct(
        public string $credentialId,
        public string $userId,
        public string $publicKeyPem,
        public int $signCount,
        public int $algorithm = -7,
        public int $createdAt = 0,
    ) {
    }
}
