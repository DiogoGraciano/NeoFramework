<?php
declare(strict_types=1);

namespace NeoFramework\I18n\Loaders;

use InvalidArgumentException;
use Stringable;

/** Shared catalog flattening and filesystem path-safety helpers for loaders. */
final class CatalogHelper
{
    private function __construct()
    {
    }

    /**
     * @param array<int|string, mixed> $entries
     * @return array<string, string>
     */
    public static function flatten(array $entries, string $prefix = ''): array
    {
        $flattened = [];

        foreach ($entries as $key => $value) {
            $keySegment = (string) $key;
            $fullKey = $prefix === '' ? $keySegment : $prefix . '.' . $keySegment;

            if (is_array($value)) {
                foreach (self::flatten($value, $fullKey) as $nestedKey => $nestedValue) {
                    $flattened[$nestedKey] = $nestedValue;
                }

                continue;
            }

            if (is_string($value) || is_int($value) || is_float($value) || $value instanceof Stringable) {
                $flattened[$fullKey] = (string) $value;
            } elseif (is_bool($value)) {
                $flattened[$fullKey] = $value ? 'true' : 'false';
            }
        }

        return $flattened;
    }

    public static function assertSafeLocale(string $locale): string
    {
        if (
            $locale === ''
            || str_contains($locale, "\0")
            || str_contains($locale, '..')
            || str_contains($locale, '/')
            || str_contains($locale, '\\')
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*$/', $locale) !== 1
        ) {
            throw new InvalidArgumentException(sprintf('Invalid locale path segment "%s".', $locale));
        }

        return $locale;
    }

    public static function resolveExistingPath(string $basePath, string $relative): ?string
    {
        $baseReal = realpath($basePath);
        if ($baseReal === false || !is_dir($baseReal)) {
            return null;
        }

        $candidate = $baseReal . DIRECTORY_SEPARATOR . $relative;
        $realCandidate = realpath($candidate);
        if ($realCandidate === false) {
            return null;
        }

        $basePrefix = rtrim($baseReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (!str_starts_with($realCandidate, $basePrefix)) {
            throw new InvalidArgumentException(sprintf('Resolved catalog path "%s" escapes base directory.', $relative));
        }

        return $realCandidate;
    }

    /** @return list<string> */
    public static function sortedFiles(string $directory, string $extension): array
    {
        $entries = scandir($directory, SCANDIR_SORT_ASCENDING);
        if ($entries === false) {
            return [];
        }

        $suffix = '.' . ltrim($extension, '.');
        $files = [];

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || !str_ends_with($entry, $suffix)) {
                continue;
            }

            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            if (is_file($path)) {
                $files[] = $path;
            }
        }

        return $files;
    }

    /** @return list<string> */
    public static function localeCandidates(string $locale): array
    {
        $candidates = [$locale];
        if (str_contains($locale, '-')) {
            $candidates[] = str_replace('-', '_', $locale);
        } elseif (str_contains($locale, '_')) {
            $candidates[] = str_replace('_', '-', $locale);
        }

        return $candidates;
    }
}
