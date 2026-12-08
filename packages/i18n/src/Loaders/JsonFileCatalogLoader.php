<?php
declare(strict_types=1);

namespace NeoFramework\I18n\Loaders;

use NeoFramework\I18n\CatalogLoaderInterface;
use RuntimeException;
use UnexpectedValueException;

final readonly class JsonFileCatalogLoader implements CatalogLoaderInterface
{
    private string $basePath;

    public function __construct(
        string $basePath,
        private bool $prefixDomainFiles = true,
    ) {
        $this->basePath = rtrim($basePath, '/\\');
    }

    /** @return array<string, string> */
    public function load(string $locale): array
    {
        CatalogHelper::assertSafeLocale($locale);

        $catalog = [];
        foreach (CatalogHelper::localeCandidates($locale) as $candidate) {
            $rootFile = CatalogHelper::resolveExistingPath($this->basePath, $candidate . '.json');
            if ($rootFile !== null && is_file($rootFile)) {
                $catalog = [...$catalog, ...$this->loadFile($rootFile, '')];
            }

            $directory = CatalogHelper::resolveExistingPath($this->basePath, $candidate);
            if ($directory !== null && is_dir($directory)) {
                foreach (CatalogHelper::sortedFiles($directory, 'json') as $file) {
                    $prefix = $this->prefixDomainFiles ? pathinfo($file, PATHINFO_FILENAME) : '';
                    $catalog = [...$catalog, ...$this->loadFile($file, $prefix)];
                }
            }

            if ($catalog !== [] || $rootFile !== null || $directory !== null) {
                break;
            }
        }

        return $catalog;
    }

    /** @return array<string, string> */
    private function loadFile(string $file, string $prefix): array
    {
        $contents = file_get_contents($file);
        if ($contents === false) {
            throw new RuntimeException(sprintf('Unable to read translation JSON file "%s".', $file));
        }

        $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new UnexpectedValueException(sprintf('Translation JSON file "%s" must decode to an array.', $file));
        }

        return CatalogHelper::flatten($decoded, $prefix);
    }
}
