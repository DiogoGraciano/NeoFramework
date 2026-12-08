<?php
declare(strict_types=1);

namespace NeoFramework\OAuth\Tests;

use NeoFramework\Core\Testing\FakeClock;
use NeoFramework\OAuth\Exceptions\WebAuthnException;
use NeoFramework\OAuth\WebAuthn\InMemoryWebAuthnStore;
use NeoFramework\OAuth\WebAuthn\WebAuthnService;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\TestCase;

final class WebAuthnServiceTest extends TestCase
{
    private const RP_ID = 'app.example.com';

    private const ORIGIN = 'https://app.example.com';

    public function testRegistrationAndAuthenticationRoundTripWithEcP256(): void
    {
        $clock = new FakeClock(1_000_000);
        $store = new InMemoryWebAuthnStore();
        $service = new WebAuthnService(self::RP_ID, 'NeoApp', self::ORIGIN, $store, $clock);

        $keyPair = $this->createEcKeyPair();
        $credentialIdB64u = self::b64u('cred-ec-1');

        $regChallenge = $service->beginRegistration('user-42', 'ana@example.com', 'Ana');
        self::assertSame(self::RP_ID, $regChallenge->rpId);
        self::assertSame(self::ORIGIN, $regChallenge->origin);
        self::assertSame('user-42', $regChallenge->userId);
        self::assertSame(1_000_300, $regChallenge->expiresAt);

        $regClientData = self::b64u(json_encode([
            'type' => 'webauthn.create',
            'challenge' => $regChallenge->challenge,
            'origin' => self::ORIGIN,
        ], JSON_THROW_ON_ERROR));

        $regAuthData = self::b64u($this->buildAuthenticatorData(self::RP_ID, flags: 0x05, signCount: 1));

        $registered = $service->finishRegistration(
            $regChallenge,
            $regClientData,
            $regAuthData,
            $keyPair['publicPem'],
            $credentialIdB64u,
        );

        self::assertSame($credentialIdB64u, $registered->credentialId);
        self::assertSame('user-42', $registered->userId);
        self::assertSame(-7, $registered->algorithm);
        self::assertSame(1, $registered->signCount);
        self::assertSame(1_000_000, $registered->createdAt);
        self::assertCount(1, $store->forUser('user-42'));

        // Authentication round-trip with monotonically increasing signCount (1 -> 2)
        $clock->advance(10);
        $authChallenge = $service->beginAuthentication('user-42');
        self::assertSame([$credentialIdB64u], array_column($authChallenge->options['allowCredentials'], 'id'));

        $clientDataRaw = json_encode([
            'type' => 'webauthn.get',
            'challenge' => $authChallenge->challenge,
            'origin' => self::ORIGIN,
        ], JSON_THROW_ON_ERROR);
        $authDataRaw = $this->buildAuthenticatorData(self::RP_ID, flags: 0x05, signCount: 2);
        $signature = $this->signAssertion($authDataRaw, $clientDataRaw, $keyPair['privateKey']);

        $authenticated = $service->finishAuthentication(
            $authChallenge,
            $credentialIdB64u,
            self::b64u($clientDataRaw),
            self::b64u($authDataRaw),
            self::b64u($signature),
        );

        self::assertSame(2, $authenticated->signCount);
        self::assertSame(2, $store->findByCredentialId($credentialIdB64u)?->signCount);
    }

    public function testRejectsWrongOriginWrongChallengeInvalidSignatureAndCloneSignCount(): void
    {
        $clock = new FakeClock(2_000_000);
        $store = new InMemoryWebAuthnStore();
        $service = new WebAuthnService(self::RP_ID, 'NeoApp', self::ORIGIN, $store, $clock);

        $keyPair = $this->createEcKeyPair();
        $otherKeyPair = $this->createEcKeyPair();
        $credId = self::b64u('cred-clone-test');

        $regChallenge = $service->beginRegistration('user-7', 'bob@example.com', 'Bob');
        $service->finishRegistration(
            $regChallenge,
            self::b64u(json_encode([
                'type' => 'webauthn.create',
                'challenge' => $regChallenge->challenge,
                'origin' => self::ORIGIN,
            ], JSON_THROW_ON_ERROR)),
            self::b64u($this->buildAuthenticatorData(self::RP_ID, flags: 0x01, signCount: 5)),
            $keyPair['publicPem'],
            $credId,
        );

        // 1. Wrong origin
        $auth1 = $service->beginAuthentication('user-7');
        $badOriginClient = json_encode([
            'type' => 'webauthn.get',
            'challenge' => $auth1->challenge,
            'origin' => 'https://evil.example.com',
        ], JSON_THROW_ON_ERROR);
        $authData6 = $this->buildAuthenticatorData(self::RP_ID, flags: 0x01, signCount: 6);
        try {
            $service->finishAuthentication(
                $auth1,
                $credId,
                self::b64u($badOriginClient),
                self::b64u($authData6),
                self::b64u($this->signAssertion($authData6, $badOriginClient, $keyPair['privateKey'])),
            );
            self::fail('Expected WebAuthnException for wrong origin.');
        } catch (WebAuthnException) {
            self::addToAssertionCount(1);
        }

        // 2. Wrong challenge
        $badChallengeClient = json_encode([
            'type' => 'webauthn.get',
            'challenge' => self::b64u('not-the-challenge'),
            'origin' => self::ORIGIN,
        ], JSON_THROW_ON_ERROR);
        try {
            $service->finishAuthentication(
                $auth1,
                $credId,
                self::b64u($badChallengeClient),
                self::b64u($authData6),
                self::b64u($this->signAssertion($authData6, $badChallengeClient, $keyPair['privateKey'])),
            );
            self::fail('Expected WebAuthnException for wrong challenge.');
        } catch (WebAuthnException) {
            self::addToAssertionCount(1);
        }

        // 3. Invalid signature (signed with wrong private key)
        $goodClient = json_encode([
            'type' => 'webauthn.get',
            'challenge' => $auth1->challenge,
            'origin' => self::ORIGIN,
        ], JSON_THROW_ON_ERROR);
        try {
            $service->finishAuthentication(
                $auth1,
                $credId,
                self::b64u($goodClient),
                self::b64u($authData6),
                self::b64u($this->signAssertion($authData6, $goodClient, $otherKeyPair['privateKey'])),
            );
            self::fail('Expected WebAuthnException for invalid signature.');
        } catch (WebAuthnException) {
            self::addToAssertionCount(1);
        }

        // 4. Regressive / cloned signCount (stored=5, incoming=5 and incoming=4 must fail)
        foreach ([5, 4, 0] as $badCount) {
            $clonedAuthData = $this->buildAuthenticatorData(self::RP_ID, flags: 0x01, signCount: $badCount);
            try {
                $service->finishAuthentication(
                    $auth1,
                    $credId,
                    self::b64u($goodClient),
                    self::b64u($clonedAuthData),
                    self::b64u($this->signAssertion($clonedAuthData, $goodClient, $keyPair['privateKey'])),
                );
                self::fail(sprintf('Expected WebAuthnException for regressive signCount %d.', $badCount));
            } catch (WebAuthnException) {
                self::addToAssertionCount(1);
            }
        }

        // 5. Missing UP flag
        $noUpAuthData = $this->buildAuthenticatorData(self::RP_ID, flags: 0x00, signCount: 6);
        try {
            $service->finishAuthentication(
                $auth1,
                $credId,
                self::b64u($goodClient),
                self::b64u($noUpAuthData),
                self::b64u($this->signAssertion($noUpAuthData, $goodClient, $keyPair['privateKey'])),
            );
            self::fail('Expected WebAuthnException when UP flag is missing.');
        } catch (WebAuthnException) {
            self::addToAssertionCount(1);
        }

        // 6. Expired challenge
        $clock->advance(300);
        $this->expectException(WebAuthnException::class);
        $service->finishAuthentication(
            $auth1,
            $credId,
            self::b64u($goodClient),
            self::b64u($authData6),
            self::b64u($this->signAssertion($authData6, $goodClient, $keyPair['privateKey'])),
        );
    }

    public function testZeroSignCounterRemainsAllowedWhenAuthenticatorDoesNotIncrement(): void
    {
        $service = new WebAuthnService(self::RP_ID, 'NeoApp', self::ORIGIN, new InMemoryWebAuthnStore(), new FakeClock(50));
        $keyPair = $this->createEcKeyPair();
        $credId = self::b64u('cred-no-counter');

        $reg = $service->beginRegistration('u-0', 'u0@example.com', 'U0');
        $service->finishRegistration(
            $reg,
            self::b64u(json_encode([
                'type' => 'webauthn.create',
                'challenge' => $reg->challenge,
                'origin' => self::ORIGIN,
            ], JSON_THROW_ON_ERROR)),
            self::b64u($this->buildAuthenticatorData(self::RP_ID, flags: 0x01, signCount: 0)),
            $keyPair['publicPem'],
            $credId,
        );

        $auth = $service->beginAuthentication();
        $clientRaw = json_encode([
            'type' => 'webauthn.get',
            'challenge' => $auth->challenge,
            'origin' => self::ORIGIN,
        ], JSON_THROW_ON_ERROR);
        $authDataRaw = $this->buildAuthenticatorData(self::RP_ID, flags: 0x01, signCount: 0);

        $cred = $service->finishAuthentication(
            $auth,
            $credId,
            self::b64u($clientRaw),
            self::b64u($authDataRaw),
            self::b64u($this->signAssertion($authDataRaw, $clientRaw, $keyPair['privateKey'])),
        );

        self::assertSame(0, $cred->signCount);
    }

    public function testRsa256RoundTripAndUserVerificationAndRpIdValidation(): void
    {
        $clock = new FakeClock(100);
        $store = new InMemoryWebAuthnStore();
        $service = new WebAuthnService(
            rpId: self::RP_ID,
            rpName: 'NeoApp',
            origin: self::ORIGIN,
            store: $store,
            clock: $clock,
            requireUserVerification: true,
        );

        $rsa = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        self::assertInstanceOf(OpenSSLAsymmetricKey::class, $rsa);
        $details = openssl_pkey_get_details($rsa);
        self::assertIsArray($details);
        $rsaPublicPem = $details['key'];
        self::assertIsString($rsaPublicPem);

        $credId = self::b64u('cred-rsa-1');
        $reg = $service->beginRegistration('u-rsa', 'rsa@example.com', 'RSA User');
        $regClient = self::b64u(json_encode([
            'type' => 'webauthn.create',
            'challenge' => $reg->challenge,
            'origin' => self::ORIGIN,
        ], JSON_THROW_ON_ERROR));

        // Missing UV flag (0x01 only, without 0x04) must fail when requireUserVerification is true
        try {
            $service->finishRegistration(
                $reg,
                $regClient,
                self::b64u($this->buildAuthenticatorData(self::RP_ID, flags: 0x01, signCount: 0)),
                $rsaPublicPem,
                $credId,
            );
            self::fail('Expected WebAuthnException when UV flag is missing.');
        } catch (WebAuthnException) {
            self::addToAssertionCount(1);
        }

        // Wrong rpIdHash must fail
        try {
            $service->finishRegistration(
                $reg,
                $regClient,
                self::b64u($this->buildAuthenticatorData('wrong.example.com', flags: 0x05, signCount: 0)),
                $rsaPublicPem,
                $credId,
            );
            self::fail('Expected WebAuthnException for mismatched rpIdHash.');
        } catch (WebAuthnException) {
            self::addToAssertionCount(1);
        }

        $registered = $service->finishRegistration(
            $reg,
            $regClient,
            self::b64u($this->buildAuthenticatorData(self::RP_ID, flags: 0x05, signCount: 10)),
            $rsaPublicPem,
            $credId,
        );
        self::assertSame(-257, $registered->algorithm);

        $auth = $service->beginAuthentication('u-rsa');
        $clientRaw = json_encode([
            'type' => 'webauthn.get',
            'challenge' => $auth->challenge,
            'origin' => self::ORIGIN,
        ], JSON_THROW_ON_ERROR);
        $authDataRaw = $this->buildAuthenticatorData(self::RP_ID, flags: 0x05, signCount: 11);

        $authenticated = $service->finishAuthentication(
            $auth,
            $credId,
            self::b64u($clientRaw),
            self::b64u($authDataRaw),
            self::b64u($this->signAssertion($authDataRaw, $clientRaw, $rsa)),
        );

        self::assertSame(11, $authenticated->signCount);
    }

    /**
     * @return array{privateKey: OpenSSLAsymmetricKey, publicPem: string}
     */
    private function createEcKeyPair(): array
    {
        $resource = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        self::assertInstanceOf(OpenSSLAsymmetricKey::class, $resource);

        $details = openssl_pkey_get_details($resource);
        self::assertIsArray($details);
        self::assertIsString($details['key'] ?? null);

        return [
            'privateKey' => $resource,
            'publicPem' => $details['key'],
        ];
    }

    private function buildAuthenticatorData(string $rpId, int $flags, int $signCount): string
    {
        return hash('sha256', $rpId, true) . chr($flags) . pack('N', $signCount);
    }

    private function signAssertion(string $authDataRaw, string $clientDataRaw, OpenSSLAsymmetricKey $privateKey): string
    {
        $payload = $authDataRaw . hash('sha256', $clientDataRaw, true);
        $signature = '';
        $ok = openssl_sign($payload, $signature, $privateKey, OPENSSL_ALGO_SHA256);
        self::assertTrue($ok);

        return $signature;
    }

    private static function b64u(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
