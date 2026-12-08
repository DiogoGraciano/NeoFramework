<?php
declare(strict_types=1);

namespace NeoFramework\I18n\Loaders;

use NeoFramework\I18n\CatalogLoaderInterface;
use UnexpectedValueException;

final readonly class PhpFileCatalogLoader implements CatalogLoaderInterface
{
    private string $basePath;

    public function __construct(string $basePath)
    {
        $this->basePath = rtrim($basePath, '/\\');
    }

    /** @return array<string, string> */
    public function load(string $locale): array
    {
        CatalogHelper::assertSafeLocale($locale);

        $directory = $this->resolveLocaleDirectory($locale);
        if ($directory === null) {
            return [];
        }

        $catalog = [];
        foreach (CatalogHelper::sortedFiles($directory, 'php') as $file) {
            $stem = pathinfo($file, PATHINFO_FILENAME);
            $data = (static fn (string $path): mixed => require $path)($file);
            if (!is_array($data)) {
                throw new UnexpectedValueException(sprintf('Translation file "%s" must return an array.', $file));
            }

            foreach (CatalogHelper::flatten($data, $stem) as $key => $value) {
                $catalog[$key] = $value;
            }
        }

        return $catalog;
    }

    private function resolveLocaleDirectory(string $locale): ?string
    {
        foreach (CatalogHelper::localeCandidates($locale) as $candidate) {
            $resolved = CatalogHelper::resolveExistingPath($this->basePath, $candidate);
            if ($resolved !== null && is_dir($resolved)) {
                return $resolved;
            }
        }

        return null;
    }
}
