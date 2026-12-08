<?php
declare(strict_types=1);

namespace NeoFramework\OAuth\WebAuthn;

use InvalidArgumentException;
use JsonException;
use NeoFramework\Core\RateLimit\ClockInterface;
use NeoFramework\Core\RateLimit\SystemClock;
use NeoFramework\OAuth\Exceptions\WebAuthnException;
use OpenSSLAsymmetricKey;

/** Serviço Passkeys/WebAuthn para registro e autenticação com verificação ECDSA/RSA e detecção de clone. */
final readonly class WebAuthnService
{
    private const FLAG_UP = 0x01;

    private const FLAG_UV = 0x04;

    private string $origin;

    public function __construct(
        private string $rpId,
        private string $rpName,
        string $origin,
        private WebAuthnCredentialStoreInterface $store = new InMemoryWebAuthnStore(),
        private ClockInterface $clock = new SystemClock(),
        private int $challengeTtlSeconds = 300,
        private bool $requireUserVerification = false,
    ) {
        if ($rpId === '') {
            throw new InvalidArgumentException('WebAuthn rpId cannot be empty.');
        }

        if ($rpName === '') {
            throw new InvalidArgumentException('WebAuthn rpName cannot be empty.');
        }

        $normalizedOrigin = rtrim($origin, '/');
        if ($normalizedOrigin === '') {
            throw new InvalidArgumentException('WebAuthn origin cannot be empty.');
        }

        if ($challengeTtlSeconds < 1) {
            throw new InvalidArgumentException('WebAuthn challenge TTL must be at least 1 second.');
        }

        $this->origin = $normalizedOrigin;
    }

    public function beginRegistration(string $userId, string $username, string $displayName): WebAuthnChallenge
    {
        if ($userId === '') {
            throw new InvalidArgumentException('WebAuthn userId cannot be empty.');
        }

        if ($username === '') {
            throw new InvalidArgumentException('WebAuthn username cannot be empty.');
        }

        $challenge = self::base64UrlEncode(random_bytes(32));
        $expiresAt = $this->clock->now() + $this->challengeTtlSeconds;

        $excludeCredentials = array_map(
            static fn (WebAuthnCredential $credential): array => [
                'type' => 'public-key',
                'id' => $credential->credentialId,
            ],
            $this->store->forUser($userId),
        );

        $options = [
            'challenge' => $challenge,
            'rp' => [
                'id' => $this->rpId,
                'name' => $this->rpName,
            ],
            'user' => [
                'id' => self::base64UrlEncode($userId),
                'name' => $username,
                'displayName' => $displayName !== '' ? $displayName : $username,
            ],
            'pubKeyCredParams' => [
                ['type' => 'public-key', 'alg' => -7],
                ['type' => 'public-key', 'alg' => -257],
            ],
            'timeout' => $this->challengeTtlSeconds * 1000,
            'attestation' => 'none',
            'authenticatorSelection' => [
                'residentKey' => 'preferred',
                'userVerification' => $this->requireUserVerification ? 'required' : 'preferred',
            ],
            'excludeCredentials' => $excludeCredentials,
        ];

        return new WebAuthnChallenge(
            challenge: $challenge,
            rpId: $this->rpId,
            origin: $this->origin,
            userId: $userId,
            expiresAt: $expiresAt,
            options: $options,
        );
    }

    public function finishRegistration(
        WebAuthnChallenge $expected,
        string $clientDataJsonB64u,
        string $authenticatorDataB64u,
        string $publicKeyPem,
        string $credentialIdB64u,
    ): WebAuthnCredential {
        $this->assertChallengeActive($expected);

        if ($expected->userId === null || $expected->userId === '') {
            throw new WebAuthnException('WebAuthn registration challenge is missing a userId.');
        }

        if ($credentialIdB64u === '' || self::base64UrlDecode($credentialIdB64u) === null) {
            throw new WebAuthnException('Invalid WebAuthn credentialId.');
        }

        if ($this->store->findByCredentialId($credentialIdB64u) !== null) {
            throw new WebAuthnException('WebAuthn credential is already registered.');
        }

        $this->parseAndValidateClientData($clientDataJsonB64u, $expected, 'webauthn.create');
        $authData = $this->parseAndValidateAuthenticatorData($authenticatorDataB64u, $expected->rpId);
        $algorithm = $this->resolvePublicKeyAlgorithm($publicKeyPem);

        $credential = new WebAuthnCredential(
            credentialId: $credentialIdB64u,
            userId: $expected->userId,
            publicKeyPem: $publicKeyPem,
            signCount: $authData['signCount'],
            algorithm: $algorithm,
            createdAt: $this->clock->now(),
        );

        $this->store->save($credential);

        return $credential;
    }

    public function beginAuthentication(?string $userId = null): WebAuthnChallenge
    {
        $challenge = self::base64UrlEncode(random_bytes(32));
        $expiresAt = $this->clock->now() + $this->challengeTtlSeconds;

        $allowCredentials = [];
        if ($userId !== null && $userId !== '') {
            $allowCredentials = array_map(
                static fn (WebAuthnCredential $credential): array => [
                    'type' => 'public-key',
                    'id' => $credential->credentialId,
                ],
                $this->store->forUser($userId),
            );
        }

        $options = [
            'challenge' => $challenge,
            'timeout' => $this->challengeTtlSeconds * 1000,
            'rpId' => $this->rpId,
            'userVerification' => $this->requireUserVerification ? 'required' : 'preferred',
            'allowCredentials' => $allowCredentials,
        ];

        return new WebAuthnChallenge(
            challenge: $challenge,
            rpId: $this->rpId,
            origin: $this->origin,
            userId: $userId,
            expiresAt: $expiresAt,
            options: $options,
        );
    }

    public function finishAuthentication(
        WebAuthnChallenge $expected,
        string $credentialIdB64u,
        string $clientDataJsonB64u,
        string $authenticatorDataB64u,
        string $signatureB64u,
    ): WebAuthnCredential {
        $this->assertChallengeActive($expected);

        if ($credentialIdB64u === '') {
            throw new WebAuthnException('WebAuthn credentialId cannot be empty.');
        }

        $credential = $this->store->findByCredentialId($credentialIdB64u);
        if ($credential === null) {
            throw new WebAuthnException('Unknown WebAuthn credential.');
        }

        if ($expected->userId !== null && $expected->userId !== '' && !hash_equals($expected->userId, $credential->userId)) {
            throw new WebAuthnException('WebAuthn credential does not belong to the expected user.');
        }

        $clientDataRaw = $this->parseAndValidateClientData($clientDataJsonB64u, $expected, 'webauthn.get');
        $authData = $this->parseAndValidateAuthenticatorData($authenticatorDataB64u, $expected->rpId);

        $signature = self::base64UrlDecode($signatureB64u);
        if ($signature === null || $signature === '') {
            throw new WebAuthnException('Invalid WebAuthn signature encoding.');
        }

        $publicKey = openssl_pkey_get_public($credential->publicKeyPem);
        if (!$publicKey instanceof OpenSSLAsymmetricKey) {
            throw new WebAuthnException('Stored WebAuthn public key is invalid.');
        }

        $signedData = $authData['raw'] . hash('sha256', $clientDataRaw, true);
        $openSslAlgo = $this->openSslAlgorithmForCose($credential->algorithm);
        $verified = openssl_verify($signedData, $signature, $publicKey, $openSslAlgo);

        if ($verified !== 1) {
            throw new WebAuthnException('WebAuthn signature verification failed.');
        }

        $newSignCount = $authData['signCount'];
        if (($credential->signCount > 0 || $newSignCount > 0) && $newSignCount <= $credential->signCount) {
            throw new WebAuthnException('WebAuthn signature counter did not increase; possible cloned authenticator.');
        }

        $this->store->updateSignCount($credential->credentialId, $newSignCount);

        return $this->store->findByCredentialId($credential->credentialId)
            ?? new WebAuthnCredential(
                credentialId: $credential->credentialId,
                userId: $credential->userId,
                publicKeyPem: $credential->publicKeyPem,
                signCount: $newSignCount,
                algorithm: $credential->algorithm,
                createdAt: $credential->createdAt,
            );
    }

    private function assertChallengeActive(WebAuthnChallenge $expected): void
    {
        if (!hash_equals($this->rpId, $expected->rpId)) {
            throw new WebAuthnException('WebAuthn rpId mismatch.');
        }

        if (!hash_equals($this->origin, rtrim($expected->origin, '/'))) {
            throw new WebAuthnException('WebAuthn challenge origin mismatch.');
        }

        if ($expected->expiresAt <= $this->clock->now()) {
            throw new WebAuthnException('WebAuthn challenge has expired.');
        }
    }

    private function parseAndValidateClientData(
        string $clientDataJsonB64u,
        WebAuthnChallenge $expected,
        string $expectedType,
    ): string {
        $raw = self::base64UrlDecode($clientDataJsonB64u);
        if ($raw === null || $raw === '') {
            throw new WebAuthnException('Invalid base64url encoding in WebAuthn clientDataJSON.');
        }

        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new WebAuthnException('Invalid JSON in WebAuthn clientDataJSON.', 0, $e);
        }

        if (!is_array($decoded)) {
            throw new WebAuthnException('WebAuthn clientDataJSON must decode to an object.');
        }

        $type = $decoded['type'] ?? null;
        if (!is_string($type) || !hash_equals($expectedType, $type)) {
            throw new WebAuthnException(sprintf('Invalid WebAuthn ceremony type; expected "%s".', $expectedType));
        }

        $challenge = $decoded['challenge'] ?? null;
        if (!is_string($challenge) || $challenge === '' || !hash_equals($expected->challenge, $challenge)) {
            throw new WebAuthnException('WebAuthn clientDataJSON challenge mismatch.');
        }

        $origin = $decoded['origin'] ?? null;
        if (!is_string($origin) || $origin === '' || !hash_equals($expected->origin, $origin)) {
            throw new WebAuthnException('WebAuthn clientDataJSON origin mismatch.');
        }

        return $raw;
    }

    /**
     * @return array{raw: string, flags: int, signCount: int}
     */
    private function parseAndValidateAuthenticatorData(string $authenticatorDataB64u, string $rpId): array
    {
        $raw = self::base64UrlDecode($authenticatorDataB64u);
        if ($raw === null || strlen($raw) < 37) {
            throw new WebAuthnException('Invalid or truncated WebAuthn authenticatorData.');
        }

        $rpIdHash = substr($raw, 0, 32);
        $expectedHash = hash('sha256', $rpId, true);
        if (!hash_equals($expectedHash, $rpIdHash)) {
            throw new WebAuthnException('WebAuthn rpIdHash mismatch.');
        }

        $flags = ord($raw[32]);
        if (($flags & self::FLAG_UP) === 0) {
            throw new WebAuthnException('WebAuthn User Present (UP) flag is not set.');
        }

        if ($this->requireUserVerification && ($flags & self::FLAG_UV) === 0) {
            throw new WebAuthnException('WebAuthn User Verified (UV) flag is required.');
        }

        $unpacked = unpack('N', substr($raw, 33, 4));
        if (!is_array($unpacked) || !isset($unpacked[1])) {
            throw new WebAuthnException('Unable to unpack WebAuthn signCount.');
        }

        return [
            'raw' => $raw,
            'flags' => $flags,
            'signCount' => (int) $unpacked[1],
        ];
    }

    private function resolvePublicKeyAlgorithm(string $publicKeyPem): int
    {
        $key = openssl_pkey_get_public($publicKeyPem);
        if (!$key instanceof OpenSSLAsymmetricKey) {
            throw new WebAuthnException('Invalid WebAuthn public key PEM.');
        }

        $details = openssl_pkey_get_details($key);
        if (!is_array($details)) {
            throw new WebAuthnException('Unable to inspect WebAuthn public key details.');
        }

        $type = $details['type'] ?? null;
        if ($type === OPENSSL_KEYTYPE_EC) {
            $curve = $details['ec']['curve_name'] ?? '';

            return match ($curve) {
                'secp384r1' => -35,
                'secp521r1' => -36,
                default => -7,
            };
        }

        if ($type === OPENSSL_KEYTYPE_RSA) {
            return -257;
        }

        throw new WebAuthnException('Unsupported WebAuthn public key type; expected EC or RSA.');
    }

    private function openSslAlgorithmForCose(int $coseAlg): int
    {
        return match ($coseAlg) {
            -7, -257 => OPENSSL_ALGO_SHA256,
            -35, -258 => OPENSSL_ALGO_SHA384,
            -36, -259 => OPENSSL_ALGO_SHA512,
            default => throw new WebAuthnException(sprintf('Unsupported WebAuthn COSE algorithm %d.', $coseAlg)),
        };
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $data): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/D', $data) !== 1) {
            return null;
        }

        $remainder = strlen($data) % 4;
        if ($remainder === 1) {
            return null;
        }

        $padded = $remainder === 0 ? $data : $data . str_repeat('=', 4 - $remainder);
        $decoded = base64_decode(strtr($padded, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
