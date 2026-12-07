<?php

declare(strict_types=1);

namespace NeoFramework\BrSupport;

final class Cep
{
    public static function isValid(string|int $value): bool
    {
        if (is_int($value)) {
            if ($value <= 0 || $value > 99999999) return false;
            $value = str_pad((string) $value, 8, '0', STR_PAD_LEFT);
        }

        return preg_match('/^\d{5}-?\d{3}$/D', $value) === 1
            && str_replace('-', '', $value) !== '00000000';
    }

    public static function format(string|int $value): string
    {
        if (is_int($value)) {
            if ($value <= 0 || $value > 99999999) throw new \InvalidArgumentException('CEP deve ter 8 dígitos.');
            $digits = str_pad((string) $value, 8, '0', STR_PAD_LEFT);
        } else {
            if (preg_match('/^[\d.\-\s]+$/D', $value) !== 1) throw new \InvalidArgumentException('CEP deve ter 8 dígitos.');
            $digits = (string) preg_replace('/\D/', '', $value);
        }

        if (strlen($digits) !== 8 || $digits === '00000000') throw new \InvalidArgumentException('CEP deve ter 8 dígitos.');

        return substr($digits, 0, 5) . '-' . substr($digits, 5, 3);
    }
}
