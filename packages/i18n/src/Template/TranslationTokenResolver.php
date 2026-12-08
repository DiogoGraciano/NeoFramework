<?php
declare(strict_types=1);

namespace NeoFramework\I18n\Template;

use NeoFramework\Core\Template;
use NeoFramework\Core\Template\TokenKind;
use NeoFramework\Core\Template\TokenResolverInterface;
use NeoFramework\I18n\LocaleTag;
use NeoFramework\I18n\TranslatorInterface;

/** Resolves `trans.*` tokens, `|trans` modifiers, and `{i18n->translate}` calls in NeoFramework templates. */
final class TranslationTokenResolver implements TokenResolverInterface
{
    private const VARIABLE_PREFIX = 'trans.';

    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly ?TokenResolverInterface $fallback = null,
        private readonly ?bool $autoEscape = null,
    ) {
    }

    /** @param array<int|string, mixed> $params */
    public function translate(string $key, array $params = [], ?string $locale = null): string
    {
        return $this->translator->trans($key, $params, $locale);
    }

    /** @param array<mixed> $token */
    public function resolveToken(array $token): string
    {
        $kind = $token[0] ?? null;

        if ($kind === TokenKind::VARIABLE || $kind === TokenKind::RAW_VARIABLE) {
            $name = isset($token[1]) && is_string($token[1]) ? $token[1] : '';
            if (str_starts_with($name, self::VARIABLE_PREFIX)) {
                $key = substr($name, strlen(self::VARIABLE_PREFIX));
                if ($key === '') {
                    return '';
                }

                $translated = $this->translator->trans($key);

                return $this->maybeEscape($translated, $kind === TokenKind::RAW_VARIABLE);
            }

            return $this->fallback?->resolveToken($token) ?? '';
        }

        if ($kind === TokenKind::MODIFIER) {
            return $this->resolveModifierToken($token);
        }

        return $this->fallback?->resolveToken($token) ?? '';
    }

    /** @param array<mixed> $token */
    private function resolveModifierToken(array $token): string
    {
        $name = isset($token[1]) && is_string($token[1]) ? $token[1] : '';
        $path = isset($token[2]) && is_array($token[2]) ? $token[2] : null;
        $chain = isset($token[3]) && is_array($token[3]) ? $token[3] : [];
        $raw = (bool) ($token[4] ?? false);

        if (!$this->chainContainsTrans($chain) && !str_starts_with($name, self::VARIABLE_PREFIX)) {
            return $this->fallback?->resolveToken($token) ?? '';
        }

        $value = $this->resolveModifierBase($name, $path);
        $alreadyEscaped = false;

        foreach ($chain as $step) {
            if (!is_array($step) || !isset($step[0]) || !is_string($step[0])) {
                continue;
            }

            $function = $step[0];
            /** @var list<string> $arguments */
            $arguments = isset($step[1]) && is_array($step[1]) ? array_values(array_map('strval', $step[1])) : [];

            if ($function === 'trans') {
                [$params, $locale] = $this->parseModifierArguments($arguments, $value);
                $value = $this->translator->trans($value, $params, $locale);
                $alreadyEscaped = false;

                continue;
            }

            if ($function === 'raw' && $arguments === []) {
                $raw = true;
                $alreadyEscaped = false;

                continue;
            }

            if (($function === 'e' || $function === 'escape') && $arguments === []) {
                $value = Template::escapeHtml($value);
                $raw = false;
                $alreadyEscaped = true;
            }
        }

        return $alreadyEscaped ? $value : $this->maybeEscape($value, $raw);
    }

    /** @param array<mixed> $chain */
    private function chainContainsTrans(array $chain): bool
    {
        foreach ($chain as $step) {
            if (is_array($step) && ($step[0] ?? null) === 'trans') {
                return true;
            }
        }

        return false;
    }

    /** @param array<mixed>|null $path */
    private function resolveModifierBase(string $name, ?array $path): string
    {
        if (str_starts_with($name, self::VARIABLE_PREFIX)) {
            return substr($name, strlen(self::VARIABLE_PREFIX));
        }

        if ($this->fallback !== null) {
            $baseToken = $path !== null ? [TokenKind::RAW_PROPERTY, $name, $path] : [TokenKind::RAW_VARIABLE, $name];
            $resolved = $this->fallback->resolveToken($baseToken);
            if ($resolved !== '') {
                return $resolved;
            }
        }

        return $name;
    }

    /**
     * @param list<string> $arguments
     * @return array{0: array<int|string, mixed>, 1: string|null}
     */
    private function parseModifierArguments(array $arguments, string $key): array
    {
        $params = [];
        $locale = null;
        $positional = 0;

        foreach ($arguments as $argument) {
            if (str_contains($argument, '=')) {
                [$paramKey, $paramValue] = explode('=', $argument, 2);
                if ($paramKey === '_locale') {
                    $locale = LocaleTag::tryNormalize($paramValue) ?? $locale;

                    continue;
                }

                if ($paramKey === 'locale' && $locale === null) {
                    $normalizedLocale = LocaleTag::tryNormalize($paramValue);
                    if ($normalizedLocale !== null) {
                        $locale = $normalizedLocale;
                    }
                }

                $params[$paramKey] = $this->castParamValue($paramValue);

                continue;
            }

            if ($locale === null && $this->looksLikeLocaleArgument($argument, $key, $positional)) {
                $locale = LocaleTag::normalize($argument);

                continue;
            }

            $params[$positional] = $this->castParamValue($argument);
            $positional++;
        }

        return [$params, $locale];
    }

    private function looksLikeLocaleArgument(string $argument, string $key, int $positionalIndex): bool
    {
        if (preg_match('/^[a-z]{2,3}[-_][A-Za-z0-9]{2,8}(?:[-_][A-Za-z0-9]{2,8})*$/', $argument) === 1) {
            return LocaleTag::tryNormalize($argument) !== null;
        }

        if (preg_match('/^[a-z]{2}$/', $argument) === 1 && $positionalIndex === 0) {
            $rawMessage = $this->translator->trans($key);

            return !str_contains($rawMessage, '{0') && !str_contains($rawMessage, ':0');
        }

        return false;
    }

    private function castParamValue(string $value): int|float|string
    {
        if (preg_match('/^-?(?:0|[1-9]\d*)$/', $value) === 1) {
            return (int) $value;
        }

        if (preg_match('/^-?(?:0|[1-9]\d*)\.\d+$/', $value) === 1) {
            return (float) $value;
        }

        return $value;
    }

    private function maybeEscape(string $value, bool $isRaw): string
    {
        if ($isRaw || $value === '' || !$this->shouldAutoEscape()) {
            return $value;
        }

        return Template::escapeHtml($value);
    }

    private function shouldAutoEscape(): bool
    {
        if ($this->autoEscape !== null) {
            return $this->autoEscape;
        }

        if ($this->fallback instanceof Template) {
            return $this->fallback->isAutoEscape();
        }

        return true;
    }
}
