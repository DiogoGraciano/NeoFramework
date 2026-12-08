<?php
declare(strict_types=1);

namespace NeoFramework\OAuth\WebAuthn;

use NeoFramework\OAuth\Exceptions\WebAuthnException;

/** Store de credenciais WebAuthn em memória para runtime e testes. */
final class InMemoryWebAuthnStore implements WebAuthnCredentialStoreInterface
{
    /** @var array<string, WebAuthnCredential> */
    private array $credentials = [];

    public function findByCredentialId(string $credentialId): ?WebAuthnCredential
    {
        return $this->credentials[$credentialId] ?? null;
    }

    public function forUser(string $userId): array
    {
        $result = [];

        foreach ($this->credentials as $credential) {
            if ($credential->userId === $userId) {
                $result[] = $credential;
            }
        }

        return $result;
    }

    public function save(WebAuthnCredential $credential): void
    {
        $this->credentials[$credential->credentialId] = $credential;
    }

    public function updateSignCount(string $credentialId, int $newSignCount): void
    {
        $existing = $this->credentials[$credentialId] ?? null;
        if ($existing === null) {
            throw new WebAuthnException(sprintf('Unknown WebAuthn credential "%s".', $credentialId));
        }

        $this->credentials[$credentialId] = new WebAuthnCredential(
            credentialId: $existing->credentialId,
            userId: $existing->userId,
            publicKeyPem: $existing->publicKeyPem,
            signCount: $newSignCount,
            algorithm: $existing->algorithm,
            createdAt: $existing->createdAt,
        );
    }
}
