<?php
declare(strict_types=1);

namespace NeoFramework\I18n;

use DateTimeInterface;
use IntlCalendar;
use IntlException;
use MessageFormatter;
use NeoFramework\Core\Http\RequestScopeContext;
use NeoFramework\Core\Http\ResettableInterface;
use NeoFramework\I18n\Loaders\ArrayCatalogLoader;
use Stringable;

/** Request-scope-safe ICU translator with regional fallback and catalog caching. */
final class Translator implements TranslatorInterface, ResettableInterface
{
    private const SCOPE_LOCALE_KEY = 'neoframework.i18n.locale';

    private readonly CatalogLoaderInterface $loader;
    private readonly string $defaultLocale;
    private readonly string $fallbackLocale;
    private string $cliLocale;

    /** @var array<string, array<string, string>> */
    private array $catalogs = [];

    public function __construct(
        ?CatalogLoaderInterface $loader = null,
        string $defaultLocale = 'en',
        ?string $fallbackLocale = null,
    ) {
        $this->loader = $loader ?? new ArrayCatalogLoader();
        $this->defaultLocale = LocaleTag::normalize($defaultLocale);
        $this->fallbackLocale = $fallbackLocale === null
            ? $this->defaultLocale
            : LocaleTag::normalize($fallbackLocale);
        $this->cliLocale = $this->defaultLocale;
    }

    /** @param array<int|string, mixed> $params */
    public function trans(string $key, array $params = [], ?string $locale = null): string
    {
        $targetLocale = $locale === null ? $this->locale() : LocaleTag::normalize($locale);
        $resolved = $this->resolveMessage($key, $targetLocale);
        if ($resolved === null) {
            return $key;
        }

        [$resolvedLocale, $message] = $resolved;
        if ($params === []) {
            return $message;
        }

        return $this->format($resolvedLocale, $message, $params);
    }

    public function has(string $key, ?string $locale = null): bool
    {
        $targetLocale = $locale === null ? $this->locale() : LocaleTag::normalize($locale);

        return $this->resolveMessage($key, $targetLocale) !== null;
    }

    public function locale(): string
    {
        $scope = RequestScopeContext::current();
        if ($scope !== null) {
            $scoped = $scope->get(self::SCOPE_LOCALE_KEY);
            if (is_string($scoped) && $scoped !== '') {
                return $scoped;
            }

            return $this->defaultLocale;
        }

        return $this->cliLocale;
    }

    public function setLocale(string $locale): void
    {
        $normalized = LocaleTag::normalize($locale);
        $scope = RequestScopeContext::current();
        if ($scope !== null) {
            $scope->set(self::SCOPE_LOCALE_KEY, $normalized);

            return;
        }

        $this->cliLocale = $normalized;
    }

    public function fallbackLocale(): string
    {
        return $this->fallbackLocale;
    }

    public function defaultLocale(): string
    {
        return $this->defaultLocale;
    }

    public function reset(): void
    {
        $this->cliLocale = $this->defaultLocale;
        RequestScopeContext::current()?->set(self::SCOPE_LOCALE_KEY, null);
    }

    /** @return array{0: string, 1: string}|null */
    private function resolveMessage(string $key, string $locale): ?array
    {
        foreach ($this->localeChain($locale) as $candidate) {
            $catalog = $this->catalogFor($candidate);
            if (array_key_exists($key, $catalog)) {
                return [$candidate, $catalog[$key]];
            }
        }

        return null;
    }

    /** @return list<string> */
    private function localeChain(string $locale): array
    {
        $candidates = LocaleTag::parents($locale);
        foreach (LocaleTag::parents($this->fallbackLocale) as $fallbackCandidate) {
            $candidates[] = $fallbackCandidate;
        }

        return array_values(array_unique($candidates));
    }

    /** @return array<string, string> */
    private function catalogFor(string $locale): array
    {
        if (!isset($this->catalogs[$locale])) {
            $this->catalogs[$locale] = $this->loader->load($locale);
        }

        return $this->catalogs[$locale];
    }

    /** @param array<int|string, mixed> $params */
    private function format(string $locale, string $message, array $params): string
    {
        $icuParams = [];
        $stringParams = [];

        foreach ($params as $name => $value) {
            $key = (string) $name;
            $cleanKey = ltrim($key, ':');

            if ($value instanceof DateTimeInterface || $value instanceof IntlCalendar || is_int($value) || is_float($value) || is_string($value)) {
                if ($cleanKey !== '' && !str_contains($key, '.') && !str_starts_with($key, ':')) {
                    $icuParams[$key] = $value;
                }
                if ($value instanceof DateTimeInterface) {
                    $stringParams[$cleanKey] = $value->format(DateTimeInterface::ATOM);
                } elseif (!$value instanceof IntlCalendar) {
                    $stringParams[$cleanKey] = (string) $value;
                }
            } elseif ($value instanceof Stringable) {
                $stringValue = (string) $value;
                if ($cleanKey !== '' && !str_contains($key, '.') && !str_starts_with($key, ':')) {
                    $icuParams[$key] = $stringValue;
                }
                $stringParams[$cleanKey] = $stringValue;
            } elseif (is_bool($value)) {
                $stringValue = $value ? 'true' : 'false';
                if ($cleanKey !== '' && !str_contains($key, '.') && !str_starts_with($key, ':')) {
                    $icuParams[$key] = $stringValue;
                }
                $stringParams[$cleanKey] = $stringValue;
            }
        }

        $formatted = null;
        if ($icuParams !== [] && str_contains($message, '{')) {
            try {
                $result = @MessageFormatter::formatMessage($locale, $message, $icuParams);
                if (is_string($result)) {
                    $formatted = $result;
                }
            } catch (IntlException) {
                $formatted = null;
            }
        }

        if ($formatted !== null) {
            return $this->interpolateColon($formatted, $stringParams);
        }

        return $this->interpolateSimple($message, $stringParams);
    }

    /** @param array<string, string> $params */
    private function interpolateColon(string $text, array $params): string
    {
        if ($params === [] || !str_contains($text, ':')) {
            return $text;
        }

        $result = preg_replace_callback(
            '/(?<![A-Za-z0-9_]):([A-Za-z0-9_.-]+)/',
            static function (array $matches) use ($params): string {
                $key = $matches[1];

                return array_key_exists($key, $params) ? $params[$key] : $matches[0];
            },
            $text
        );

        return $result ?? $text;
    }

    /** @param array<string, string> $params */
    private function interpolateSimple(string $text, array $params): string
    {
        if ($params === [] || (!str_contains($text, '{') && !str_contains($text, ':'))) {
            return $text;
        }

        $result = preg_replace_callback(
            '/\{([^{}]+)\}|(?<![A-Za-z0-9_]):([A-Za-z0-9_.-]+)/',
            static function (array $matches) use ($params): string {
                $key = $matches[1] !== '' ? $matches[1] : ($matches[2] ?? '');

                return array_key_exists($key, $params) ? $params[$key] : $matches[0];
            },
            $text
        );

        return $result ?? $text;
    }
}
