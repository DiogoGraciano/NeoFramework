<?php
declare(strict_types=1);

namespace NeoFramework\OAuth\TwoFactor;

use InvalidArgumentException;
use NeoFramework\Core\RateLimit\ClockInterface;
use NeoFramework\Core\RateLimit\SystemClock;

/** Serviço TOTP compatível com RFC 6238 / RFC 4226 e Base32 (RFC 4648). */
final readonly class TotpService
{
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private const ALGORITHMS = ['sha1', 'sha256', 'sha512'];

    private string $algorithm;

    public function __construct(
        private int $digits = 6,
        private int $period = 30,
        string $algorithm = 'sha1',
        private ClockInterface $clock = new SystemClock(),
    ) {
        if ($digits < 6 || $digits > 8) {
            throw new InvalidArgumentException('TOTP digits must be between 6 and 8.');
        }

        if ($period < 1) {
            throw new InvalidArgumentException('TOTP period must be at least 1 second.');
        }

        $normalizedAlgorithm = strtolower($algorithm);
        if (!in_array($normalizedAlgorithm, self::ALGORITHMS, true)) {
            throw new InvalidArgumentException(sprintf(
                'Unsupported TOTP algorithm "%s". Allowed: sha1, sha256, sha512.',
                $algorithm,
            ));
        }

        $this->algorithm = $normalizedAlgorithm;
    }

    public function generateSecret(int $bytes = 20): string
    {
        if ($bytes < 16) {
            throw new InvalidArgumentException('TOTP secret must be at least 16 bytes (128 bits).');
        }

        return self::base32Encode(random_bytes($bytes));
    }

    public function provisioningUri(
        #[\SensitiveParameter] string $secret,
        string $account,
        string $issuer,
    ): string {
        if ($account === '') {
            throw new InvalidArgumentException('TOTP account cannot be empty.');
        }

        if ($issuer === '') {
            throw new InvalidArgumentException('TOTP issuer cannot be empty.');
        }

        $normalizedSecret = self::normalizeBase32($secret);
        if ($normalizedSecret === '' || self::base32Decode($normalizedSecret) === '') {
            throw new InvalidArgumentException('TOTP secret cannot be empty.');
        }

        $label = rawurlencode($issuer) . ':' . rawurlencode($account);
        $query = http_build_query([
            'secret' => $normalizedSecret,
            'issuer' => $issuer,
            'algorithm' => strtoupper($this->algorithm),
            'digits' => $this->digits,
            'period' => $this->period,
        ], '', '&', PHP_QUERY_RFC3986);

        return sprintf('otpauth://totp/%s?%s', $label, $query);
    }

    public function codeAt(#[\SensitiveParameter] string $secret, ?int $timestamp = null): string
    {
        $ts = $timestamp ?? $this->clock->now();
        if ($ts < 0) {
            throw new InvalidArgumentException('TOTP timestamp must be non-negative.');
        }

        $key = self::base32Decode($secret);
        if ($key === '') {
            throw new InvalidArgumentException('TOTP secret cannot be empty.');
        }

        $counter = intdiv($ts, $this->period);
        $counterBytes = pack('J', $counter);
        $hash = hash_hmac($this->algorithm, $counterBytes, $key, true);

        $offset = ord($hash[strlen($hash) - 1]) & 0x0f;
        $binary = ((ord($hash[$offset]) & 0x7f) << 24)
            | ((ord($hash[$offset + 1]) & 0xff) << 16)
            | ((ord($hash[$offset + 2]) & 0xff) << 8)
            | (ord($hash[$offset + 3]) & 0xff);

        $modulo = 10 ** $this->digits;
        $otp = $binary % $modulo;

        return str_pad((string) $otp, $this->digits, '0', STR_PAD_LEFT);
    }

    public function verify(
        #[\SensitiveParameter] string $secret,
        #[\SensitiveParameter] string $code,
        int $window = 1,
    ): bool {
        if ($window < 0) {
            throw new InvalidArgumentException('TOTP verification window must be non-negative.');
        }

        if (preg_match('/^\d{' . $this->digits . '}$/D', $code) !== 1) {
            return false;
        }

        $now = $this->clock->now();
        $matched = false;

        for ($offset = -$window; $offset <= $window; $offset++) {
            $ts = $now + ($offset * $this->period);
            if ($ts < 0) {
                continue;
            }

            $expected = $this->codeAt($secret, $ts);
            if (hash_equals($expected, $code)) {
                $matched = true;
            }
        }

        return $matched;
    }

    public static function base32Encode(#[\SensitiveParameter] string $binary): string
    {
        $length = strlen($binary);
        if ($length === 0) {
            return '';
        }

        $buffer = 0;
        $bitsLeft = 0;
        $output = '';

        for ($i = 0; $i < $length; $i++) {
            $buffer = ($buffer << 8) | ord($binary[$i]);
            $bitsLeft += 8;

            while ($bitsLeft >= 5) {
                $bitsLeft -= 5;
                $output .= self::BASE32_ALPHABET[($buffer >> $bitsLeft) & 0x1f];
            }
        }

        if ($bitsLeft > 0) {
            $output .= self::BASE32_ALPHABET[($buffer << (5 - $bitsLeft)) & 0x1f];
        }

        return $output;
    }

    public static function base32Decode(#[\SensitiveParameter] string $encoded): string
    {
        $clean = self::normalizeBase32($encoded);
        if ($clean === '') {
            return '';
        }

        $buffer = 0;
        $bitsLeft = 0;
        $output = '';
        $length = strlen($clean);

        for ($i = 0; $i < $length; $i++) {
            $index = strpos(self::BASE32_ALPHABET, $clean[$i]);
            if ($index === false) {
                throw new InvalidArgumentException('Invalid Base32 character in TOTP secret.');
            }

            $buffer = ($buffer << 5) | $index;
            $bitsLeft += 5;

            if ($bitsLeft >= 8) {
                $bitsLeft -= 8;
                $output .= chr(($buffer >> $bitsLeft) & 0xff);
            }
        }

        return $output;
    }

    private static function normalizeBase32(string $encoded): string
    {
        $stripped = str_replace([' ', '-', "\r", "\n", "\t"], '', $encoded);

        return rtrim(strtoupper($stripped), '=');
    }
}
