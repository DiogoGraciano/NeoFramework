<?php
declare(strict_types=1);

namespace NeoFramework\I18n;

/** Negotiates the best supported locale from an HTTP Accept-Language header. */
final class LocaleNegotiator
{
    /** @var list<string> */
    private readonly array $supportedLocales;
    private readonly string $defaultLocale;

    /** @param list<string> $supportedLocales */
    public function __construct(
        array $supportedLocales = [],
        ?string $defaultLocale = null,
    ) {
        $this->supportedLocales = self::normalizeList($supportedLocales);
        $fallback = $defaultLocale ?? ($this->supportedLocales[0] ?? 'en');
        $this->defaultLocale = LocaleTag::normalize($fallback);
    }

    /** @return list<string> */
    public function supportedLocales(): array
    {
        return $this->supportedLocales;
    }

    public function defaultLocale(): string
    {
        return $this->defaultLocale;
    }

    /** @param list<string>|null $supportedLocales */
    public function negotiate(?string $acceptLanguage, ?array $supportedLocales = null, ?string $defaultLocale = null): string
    {
        $supported = $supportedLocales !== null ? self::normalizeList($supportedLocales) : $this->supportedLocales;
        $fallback = $defaultLocale !== null ? LocaleTag::normalize($defaultLocale) : $this->defaultLocale;

        $candidates = $this->parse($acceptLanguage);
        foreach ($candidates as $candidate) {
            $tag = $candidate['locale'];
            if ($tag === '*') {
                return $fallback;
            }

            if ($supported === []) {
                return $tag;
            }

            $matched = self::matchSupported($tag, $supported);
            if ($matched !== null) {
                return $matched;
            }
        }

        return $fallback;
    }

    /**
     * Parses an Accept-Language header sorted by descending quality and header order.
     *
     * @return list<array{locale: string, quality: float}>
     */
    public function parse(?string $acceptLanguage): array
    {
        if ($acceptLanguage === null || trim($acceptLanguage) === '') {
            return [];
        }

        $parsed = [];
        foreach (explode(',', $acceptLanguage) as $index => $segment) {
            $item = trim($segment);
            if ($item === '') {
                continue;
            }

            $parts = explode(';', $item);
            $rawTag = trim(array_shift($parts));
            if ($rawTag === '') {
                continue;
            }

            $quality = $this->parseQuality($parts);
            if ($quality === null || $quality <= 0.0) {
                continue;
            }

            if ($rawTag === '*') {
                $parsed[] = ['locale' => '*', 'quality' => $quality, 'index' => $index];

                continue;
            }

            $normalized = LocaleTag::tryNormalize($rawTag);
            if ($normalized === null) {
                continue;
            }

            $parsed[] = ['locale' => $normalized, 'quality' => $quality, 'index' => $index];
        }

        usort(
            $parsed,
            static function (array $left, array $right): int {
                $qualityCmp = $right['quality'] <=> $left['quality'];
                if ($qualityCmp !== 0) {
                    return $qualityCmp;
                }

                $wildcardCmp = ($left['locale'] === '*') <=> ($right['locale'] === '*');
                if ($wildcardCmp !== 0) {
                    return $wildcardCmp;
                }

                return $left['index'] <=> $right['index'];
            }
        );

        return array_map(
            static fn (array $entry): array => ['locale' => $entry['locale'], 'quality' => $entry['quality']],
            $parsed
        );
    }

    /** @param list<string> $supported */
    public static function matchSupported(string $candidate, array $supported): ?string
    {
        $normalizedCandidate = LocaleTag::tryNormalize($candidate);
        if ($normalizedCandidate === null || $supported === []) {
            return null;
        }

        $normalizedSupported = self::normalizeList($supported);
        $lowerLookup = [];
        foreach ($normalizedSupported as $entry) {
            $lowerLookup[strtolower($entry)] = $entry;
        }

        // 1. Exact and ancestor subtag matches (e.g. pt-BR -> pt-BR, then pt)
        foreach (LocaleTag::parents($normalizedCandidate) as $ancestor) {
            $key = strtolower($ancestor);
            if (isset($lowerLookup[$key])) {
                return $lowerLookup[$key];
            }
        }

        // 2. Primary language prefix match (e.g. pt -> pt-BR, or pt-PT -> pt-BR)
        $primary = LocaleTag::primaryLanguage($normalizedCandidate);
        foreach ($normalizedSupported as $entry) {
            if (LocaleTag::primaryLanguage($entry) === $primary) {
                return $entry;
            }
        }

        return null;
    }

    /** @param list<string> $parameters */
    private function parseQuality(array $parameters): ?float
    {
        $quality = 1.0;

        foreach ($parameters as $param) {
            $trimmed = trim($param);
            if ($trimmed === '') {
                continue;
            }

            if (preg_match('/^q\s*=\s*(.+)$/i', $trimmed, $matches) !== 1) {
                continue;
            }

            $raw = trim($matches[1]);
            if (preg_match('/^(?:0(?:\.\d+)?|1(?:\.0+)?)$/', $raw) !== 1) {
                return null;
            }

            $value = (float) $raw;
            if ($value < 0.0 || $value > 1.0) {
                return null;
            }

            $quality = $value;
        }

        return $quality;
    }

    /**
     * @param list<string> $locales
     * @return list<string>
     */
    private static function normalizeList(array $locales): array
    {
        $normalized = [];
        foreach ($locales as $locale) {
            $tag = LocaleTag::tryNormalize($locale);
            if ($tag !== null && !in_array($tag, $normalized, true)) {
                $normalized[] = $tag;
            }
        }

        return $normalized;
    }
}
