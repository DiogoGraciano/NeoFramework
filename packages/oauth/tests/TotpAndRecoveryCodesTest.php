<?php
declare(strict_types=1);

namespace NeoFramework\OAuth\Tests;

use InvalidArgumentException;
use NeoFramework\Core\Testing\FakeClock;
use NeoFramework\OAuth\TwoFactor\RecoveryCodes;
use NeoFramework\OAuth\TwoFactor\TotpService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TotpAndRecoveryCodesTest extends TestCase
{
    #[DataProvider('rfc6238Vectors')]
    public function testRfc6238TestVectors(string $algorithm, string $rawSecret, int $timestamp, string $expectedOtp): void
    {
        $totp = new TotpService(digits: 8, period: 30, algorithm: $algorithm);
        $base32Secret = TotpService::base32Encode($rawSecret);

        self::assertSame($expectedOtp, $totp->codeAt($base32Secret, $timestamp));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: int, 3: string}>
     */
    public static function rfc6238Vectors(): iterable
    {
        $sha1Secret = '12345678901234567890';
        $sha256Secret = '12345678901234567890123456789012';
        $sha512Secret = '1234567890123456789012345678901234567890123456789012345678901234';

        yield 'sha1 t=59' => ['sha1', $sha1Secret, 59, '94287082'];
        yield 'sha256 t=59' => ['sha256', $sha256Secret, 59, '46119246'];
        yield 'sha512 t=59' => ['sha512', $sha512Secret, 59, '90693936'];

        yield 'sha1 t=1111111109' => ['sha1', $sha1Secret, 1_111_111_109, '07081804'];
        yield 'sha256 t=1111111109' => ['sha256', $sha256Secret, 1_111_111_109, '68084774'];
        yield 'sha512 t=1111111109' => ['sha512', $sha512Secret, 1_111_111_109, '25091201'];

        yield 'sha1 t=1111111111' => ['sha1', $sha1Secret, 1_111_111_111, '14050471'];
        yield 'sha256 t=1111111111' => ['sha256', $sha256Secret, 1_111_111_111, '67062674'];
        yield 'sha512 t=1111111111' => ['sha512', $sha512Secret, 1_111_111_111, '99943326'];

        yield 'sha1 t=1234567890' => ['sha1', $sha1Secret, 1_234_567_890, '89005924'];
        yield 'sha256 t=1234567890' => ['sha256', $sha256Secret, 1_234_567_890, '91819424'];
        yield 'sha512 t=1234567890' => ['sha512', $sha512Secret, 1_234_567_890, '93441116'];

        yield 'sha1 t=2000000000' => ['sha1', $sha1Secret, 2_000_000_000, '69279037'];
        yield 'sha256 t=2000000000' => ['sha256', $sha256Secret, 2_000_000_000, '90698825'];
        yield 'sha512 t=2000000000' => ['sha512', $sha512Secret, 2_000_000_000, '38618901'];

        yield 'sha1 t=20000000000' => ['sha1', $sha1Secret, 20_000_000_000, '65353130'];
        yield 'sha256 t=20000000000' => ['sha256', $sha256Secret, 20_000_000_000, '77737706'];
        yield 'sha512 t=20000000000' => ['sha512', $sha512Secret, 20_000_000_000, '47863826'];
    }

    #[DataProvider('base32Rfc4648Vectors')]
    public function testBase32EncodeDecodeRfc4648(string $plain, string $expectedBase32): void
    {
        self::assertSame($expectedBase32, TotpService::base32Encode($plain));
        self::assertSame($plain, TotpService::base32Decode($expectedBase32));
        self::assertSame($plain, TotpService::base32Decode(strtolower($expectedBase32) . '==='));
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function base32Rfc4648Vectors(): iterable
    {
        yield 'empty' => ['', ''];
        yield 'f' => ['f', 'MY'];
        yield 'fo' => ['fo', 'MZXQ'];
        yield 'foo' => ['foo', 'MZXW6'];
        yield 'foob' => ['foob', 'MZXW6YQ'];
        yield 'fooba' => ['fooba', 'MZXW6YTB'];
        yield 'foobar' => ['foobar', 'MZXW6YTBOI'];
    }

    public function testBase32DecodeRejectsInvalidCharacters(): void
    {
        $this->expectException(InvalidArgumentException::class);
        TotpService::base32Decode('INVALID!0189');
    }

    public function testTotpSkewWindowAndProvisioningUriWithFakeClock(): void
    {
        $clock = new FakeClock(3_000);
        $totp = new TotpService(digits: 6, period: 30, algorithm: 'sha1', clock: $clock);

        $secret = $totp->generateSecret(20);
        self::assertSame(32, strlen($secret));

        $uri = $totp->provisioningUri($secret, 'maria@example.com', 'NeoApp');
        self::assertSame(
            sprintf(
                'otpauth://totp/NeoApp:maria%%40example.com?secret=%s&issuer=NeoApp&algorithm=SHA1&digits=6&period=30',
                $secret,
            ),
            $uri,
        );

        $codeAt3000 = $totp->codeAt($secret);
        self::assertTrue($totp->verify($secret, $codeAt3000, window: 0));

        // +1 step (3030) accepted with window=1, rejected with window=0
        $clock->set(3_030);
        self::assertFalse($totp->verify($secret, $codeAt3000, window: 0));
        self::assertTrue($totp->verify($secret, $codeAt3000, window: 1));

        // -1 step (2970) accepted with window=1
        $clock->set(2_970);
        self::assertTrue($totp->verify($secret, $codeAt3000, window: 1));

        // +2 steps (3060) rejected with window=1
        $clock->set(3_060);
        self::assertFalse($totp->verify($secret, $codeAt3000, window: 1));
        self::assertFalse($totp->verify($secret, 'not-digits', window: 1));
    }

    public function testRecoveryCodesGenerateVerifyAndConsume(): void
    {
        $recovery = new RecoveryCodes();
        $codes = $recovery->generate(4);

        self::assertCount(4, $codes);
        self::assertCount(4, array_unique($codes));
        self::assertMatchesRegularExpression('/^[2-9A-HJ-NP-Z]{5}-[2-9A-HJ-NP-Z]{5}$/', $codes[0]);

        $hashes = array_map($recovery->hash(...), $codes);

        // Accepts lowercase and stripped formatting
        $normalizedVariant = strtolower(str_replace('-', ' ', $codes[1]));
        self::assertTrue($recovery->verify($normalizedVariant, $hashes[1]));
        self::assertFalse($recovery->verify('WRONG-CODE1', $hashes[1]));

        $remaining = $recovery->consume($normalizedVariant, $hashes);
        self::assertIsArray($remaining);
        self::assertCount(3, $remaining);
        self::assertNotContains($hashes[1], $remaining);

        // Consuming the same code again or an invalid code returns null
        self::assertNull($recovery->consume($codes[1], $remaining));
        self::assertNull($recovery->consume('INVAL-ID000', $remaining));

        // HMAC mode also works deterministically
        $hmacRecovery = new RecoveryCodes(hmacSecret: 'my-server-recovery-pepper-key');
        $hmacCodes = $hmacRecovery->generate(2);
        $hmacHashes = array_map($hmacRecovery->hash(...), $hmacCodes);
        self::assertCount(1, $hmacRecovery->consume(strtolower($hmacCodes[0]), $hmacHashes) ?? []);
    }
}
