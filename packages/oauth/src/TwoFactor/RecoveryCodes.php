<?php
declare(strict_types=1);

namespace NeoFramework\OAuth\TwoFactor;

use InvalidArgumentException;

/** Gerador, normalizador e verificador de códigos de recuperação 2FA de uso único. */
final readonly class RecoveryCodes
{
    private const ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    public function __construct(
        private int $segments = 2,
        private int $segmentLength = 5,
        #[\SensitiveParameter] private ?string $hmacSecret = null,
    ) {
        if ($segments < 1) {
            throw new InvalidArgumentException('Recovery code segments must be at least 1.');
        }

        if ($segmentLength < 4) {
            throw new InvalidArgumentException('Recovery code segment length must be at least 4.');
        }

        if ($hmacSecret !== null && $hmacSecret === '') {
            throw new InvalidArgumentException('Recovery code HMAC secret cannot be empty.');
        }
    }

    /**
     * @return list<string>
     */
    public function generate(int $count = 8): array
    {
        if ($count < 1) {
            throw new InvalidArgumentException('Recovery code count must be at least 1.');
        }

        $codes = [];
        $seen = [];
        $maxIndex = strlen(self::ALPHABET) - 1;

        while (count($codes) < $count) {
            $parts = [];
            for ($s = 0; $s < $this->segments; $s++) {
                $segment = '';
                for ($i = 0; $i < $this->segmentLength; $i++) {
                    $segment .= self::ALPHABET[random_int(0, $maxIndex)];
                }
                $parts[] = $segment;
            }

            $code = implode('-', $parts);
            if (!isset($seen[$code])) {
                $seen[$code] = true;
                $codes[] = $code;
            }
        }

        return $codes;
    }

    public function hash(#[\SensitiveParameter] string $code): string
    {
        $normalized = self::normalize($code);
        if ($normalized === '') {
            throw new InvalidArgumentException('Recovery code cannot be empty.');
        }

        if ($this->hmacSecret !== null) {
            return hash_hmac('sha256', $normalized, $this->hmacSecret);
        }

        return password_hash($normalized, PASSWORD_DEFAULT);
    }

    public function verify(#[\SensitiveParameter] string $code, string $hash): bool
    {
        $normalized = self::normalize($code);
        if ($normalized === '' || $hash === '') {
            return false;
        }

        if ($this->hmacSecret !== null) {
            $expected = hash_hmac('sha256', $normalized, $this->hmacSecret);

            return hash_equals($expected, $hash);
        }

        return password_verify($normalized, $hash);
    }

    /**
     * Consome um código válido removendo apenas o hash correspondente da lista armazenada.
     *
     * @param list<string> $hashes
     *
     * @return list<string>|null
     */
    public function consume(#[\SensitiveParameter] string $code, array $hashes): ?array
    {
        $normalized = self::normalize($code);
        if ($normalized === '') {
            return null;
        }

        $matchedIndex = null;
        foreach ($hashes as $index => $hash) {
            if ($hash === '') {
                continue;
            }

            if ($this->verify($normalized, $hash)) {
                $matchedIndex = $index;

                break;
            }
        }

        if ($matchedIndex === null) {
            return null;
        }

        unset($hashes[$matchedIndex]);

        return array_values($hashes);
    }

    private static function normalize(#[\SensitiveParameter] string $code): string
    {
        $clean = preg_replace('/[^A-Za-z0-9]/', '', $code);
        if ($clean === null) {
            return '';
        }

        return strtoupper($clean);
    }
}
