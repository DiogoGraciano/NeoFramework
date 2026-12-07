<?php

declare(strict_types=1);

namespace NeoFramework\BrSupport;

final class Cnpj
{
    /**
     * Valida CNPJ numérico tradicional e CNPJ alfanumérico (IN RFB nº 2.229/2024).
     */
    public static function isValid(string|int $value): bool
    {
        $normalized = self::normalize($value);
        if (strlen($normalized) !== 14) return false;
        if (preg_match('/^[A-Z0-9]{12}[0-9]{2}$/D', $normalized) !== 1) return false;
        if (preg_match('/^([A-Z0-9])\1{13}$/D', $normalized) === 1) return false;

        return self::checkDigit($normalized, 12, 5) && self::checkDigit($normalized, 13, 6);
    }

    public static function format(string|int $value): string
    {
        $normalized = self::normalize($value);
        if (strlen($normalized) !== 14 || preg_match('/^[A-Z0-9]{12}[0-9]{2}$/D', $normalized) !== 1) {
            throw new \InvalidArgumentException('CNPJ deve ter 14 caracteres válidos.');
        }

        return sprintf('%s.%s.%s/%s-%s', substr($normalized, 0, 2), substr($normalized, 2, 3), substr($normalized, 5, 3), substr($normalized, 8, 4), substr($normalized, 12, 2));
    }

    private static function checkDigit(string $value, int $length, int $weight): bool
    {
        $sum = 0;
        for ($index = 0; $index < $length; ++$index) {
            // IN RFB nº 2.229/2024: valor = ASCII - 48 ('0'..'9' => 0..9, 'A'..'Z' => 17..42).
            $sum += (ord($value[$index]) - 48) * $weight;
            $weight = $weight === 2 ? 9 : $weight - 1;
        }

        $expected = $sum % 11 < 2 ? 0 : 11 - $sum % 11;

        return (int) $value[$length] === $expected;
    }

    private static function normalize(string|int $value): string
    {
        if (is_int($value)) {
            if ($value < 0) return '';

            return str_pad((string) $value, 14, '0', STR_PAD_LEFT);
        }

        $upper = strtoupper(trim($value));
        if (preg_match('/^[A-Z0-9.\-\/\s]+$/D', $upper) !== 1) {
            return '';
        }

        return (string) preg_replace('/[^A-Z0-9]/', '', $upper);
    }
}
