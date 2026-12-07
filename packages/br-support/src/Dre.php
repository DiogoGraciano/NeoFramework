<?php

declare(strict_types=1);

namespace NeoFramework\BrSupport;

final class Dre
{
    public static function isValid(string|int $value): bool
    {
        return preg_match('/^\d(?:\.\d){0,2}(?:\.\d{1,2})?$/D', (string) $value) === 1;
    }

    public static function format(string|int $value): string
    {
        $raw = trim((string) $value);
        if (self::isValid($raw)) {
            return $raw;
        }

        if (preg_match('/^[\d.\s]+$/D', $raw) !== 1) {
            throw new \InvalidArgumentException('Código DRE inválido.');
        }

        $digits = (string) preg_replace('/\D/', '', $raw);
        $len = strlen($digits);
        if ($len === 0 || $len > 5) {
            throw new \InvalidArgumentException('Código DRE deve ter entre 1 e 5 dígitos.');
        }

        if ($len === 5) {
            return $digits[0] . '.' . $digits[1] . '.' . $digits[2] . '.' . substr($digits, 3, 2);
        }

        return implode('.', str_split($digits, 1));
    }
}
