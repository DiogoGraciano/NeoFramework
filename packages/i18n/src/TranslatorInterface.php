<?php
declare(strict_types=1);

namespace NeoFramework\I18n;

interface TranslatorInterface
{
    /** @param array<int|string, mixed> $params */
    public function trans(string $key, array $params = [], ?string $locale = null): string;

    public function has(string $key, ?string $locale = null): bool;

    public function locale(): string;

    public function setLocale(string $locale): void;

    public function fallbackLocale(): string;
}
