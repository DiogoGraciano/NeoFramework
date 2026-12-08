<?php
declare(strict_types=1);

namespace NeoFramework\I18n;

interface CatalogLoaderInterface
{
    /** @return array<string, string> */
    public function load(string $locale): array;
}
