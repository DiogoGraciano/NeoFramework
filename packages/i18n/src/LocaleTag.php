<?php
declare(strict_types=1);

namespace NeoFramework\I18n;

use InvalidArgumentException;

/** Normalizes and validates BCP-47 locale tags across translator and HTTP negotiation. */
final class LocaleTag
{
    private function __construct()
    {
    }

    public static function normalize(string $locale): string
    {
        $normalized = self::tryNormalize($locale);
        if ($normalized === null) {
            throw new InvalidArgumentException(sprintf('Invalid locale "%s".', $locale));
        }

        return $normalized;
    }

    public static function tryNormalize(string $locale): ?string
    {
        $trimmed = trim($locale);
        if ($trimmed === '') {
            return null;
        }

        $replaced = str_replace('_', '-', $trimmed);
        if (preg_match('/^[A-Za-z]{1,8}(?:-[A-Za-z0-9]{1,8})*$/', $replaced) !== 1) {
            return null;
        }

        $parts = explode('-', $replaced);
        $normalized = [];
        $afterSingleton = false;

        foreach ($parts as $index => $part) {
            if ($index === 0) {
                $normalized[] = strtolower($part);
                if (strlen($part) === 1) {
                    $afterSingleton = true;
                }

                continue;
            }

            if ($afterSingleton) {
                $normalized[] = strtolower($part);

                continue;
            }

            $length = strlen($part);
            if ($length === 1) {
                $normalized[] = strtolower($part);
                $afterSingleton = true;
            } elseif ($length === 4 && ctype_alpha($part)) {
                $normalized[] = ucfirst(strtolower($part));
            } elseif (($length === 2 && ctype_alpha($part)) || ($length === 3 && ctype_digit($part))) {
                $normalized[] = strtoupper($part);
            } else {
                $normalized[] = strtolower($part);
            }
        }

        return implode('-', $normalized);
    }

    /**
     * Returns the normalized tag followed by progressively less specific parent tags.
     *
     * @return list<string>
     */
    public static function parents(string $locale): array
    {
        $normalized = self::normalize($locale);
        $parts = explode('-', $normalized);
        $chain = [];

        while ($parts !== []) {
            $chain[] = implode('-', $parts);
            array_pop($parts);
        }

        return $chain;
    }

    public static function primaryLanguage(string $locale): string
    {
        $parts = explode('-', self::normalize($locale));

        return strtolower($parts[0]);
    }
}
