<?php
declare(strict_types=1);

namespace NeoFramework\OAuth\WebAuthn;

/** Contrato de persistência de credenciais WebAuthn/Passkeys e atualização do contador anti-clone. */
interface WebAuthnCredentialStoreInterface
{
    public function findByCredentialId(string $credentialId): ?WebAuthnCredential;

    /**
     * @return list<WebAuthnCredential>
     */
    public function forUser(string $userId): array;

    public function save(WebAuthnCredential $credential): void;

    public function updateSignCount(string $credentialId, int $newSignCount): void;
}
