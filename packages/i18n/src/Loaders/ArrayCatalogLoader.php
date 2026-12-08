<?php
declare(strict_types=1);

namespace NeoFramework\I18n\Loaders;

use NeoFramework\I18n\CatalogLoaderInterface;
use NeoFramework\I18n\LocaleTag;

final readonly class ArrayCatalogLoader implements CatalogLoaderInterface
{
    /** @param array<string, array<int|string, mixed>> $catalogs */
    public function __construct(private array $catalogs = [])
    {
    }

    /** @return array<string, string> */
    public function load(string $locale): array
    {
        if (isset($this->catalogs[$locale])) {
            return CatalogHelper::flatten($this->catalogs[$locale]);
        }

        $normalizedTarget = LocaleTag::tryNormalize($locale);
        if ($normalizedTarget === null) {
            return [];
        }

        foreach ($this->catalogs as $candidateLocale => $entries) {
            if (LocaleTag::tryNormalize((string) $candidateLocale) === $normalizedTarget) {
                return CatalogHelper::flatten($entries);
            }
        }

        return [];
    }
}
