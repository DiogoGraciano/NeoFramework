<?php
declare(strict_types=1);

namespace NeoFramework\Tinker;

use Closure;
use FilesystemIterator;
use NeoFramework\Core\Support\ProjectRoot;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Discovers PSR-4 application classes and registers short-name aliases via SPL autoloading.
 */
final class ClassAliaser
{
    /** @var array<string,string> */
    private readonly array $directories;

    /** @var array<string,string>|null */
    private ?array $aliases = null;

    /** @var array<string,string> */
    private array $files = [];

    /** @var (Closure(string): void)|null */
    private ?Closure $autoloader = null;

    /**
     * @param array<string,string>|null $directories Map of directory path => PSR-4 namespace prefix
     */
    public function __construct(?array $directories = null, ?string $projectRoot = null)
    {
        $configured = $directories ?? self::defaultDirectories($projectRoot);
        $normalized = [];

        foreach ($configured as $directory => $prefix) {
            $cleanPrefix = trim($prefix, '\\');
            $normalized[$directory] = $cleanPrefix === '' ? '' : $cleanPrefix . '\\';
        }

        $this->directories = $normalized;
    }

    /**
     * Default application directories scanned when no custom directories are provided.
     *
     * @return array<string,string>
     */
    public static function defaultDirectories(?string $projectRoot = null): array
    {
        $root = rtrim($projectRoot ?? ProjectRoot::path(), '/\\');

        return [
            $root . DIRECTORY_SEPARATOR . 'App' . DIRECTORY_SEPARATOR . 'Models' => 'App\\Models\\',
            $root . DIRECTORY_SEPARATOR . 'App' . DIRECTORY_SEPARATOR . 'Services' => 'App\\Services\\',
            $root . DIRECTORY_SEPARATOR . 'App' . DIRECTORY_SEPARATOR . 'Controllers' => 'App\\Controllers\\',
            $root . DIRECTORY_SEPARATOR . 'App' . DIRECTORY_SEPARATOR . 'Enums' => 'App\\Enums\\',
        ];
    }

    /**
     * Return all unambiguous short-name => FQCN mappings discovered in configured directories.
     *
     * @return array<string,string>
     */
    public function aliases(): array
    {
        if ($this->aliases === null) {
            $this->discover();
        }

        return $this->aliases ?? [];
    }

    public function resolve(string $shortName): ?string
    {
        $normalized = ltrim($shortName, '\\');

        return $this->aliases()[$normalized] ?? null;
    }

    /**
     * Register an idempotent SPL autoloader that creates short-name class aliases on demand.
     */
    public function register(): void
    {
        if ($this->autoloader !== null) {
            return;
        }

        $this->aliases();

        $autoloader = function (string $class): void {
            if (str_contains($class, '\\')) {
                return;
            }

            $fqcn = $this->aliases()[$class] ?? null;
            if ($fqcn === null) {
                return;
            }

            if (!class_exists($fqcn) && !interface_exists($fqcn) && !trait_exists($fqcn)) {
                $file = $this->files[$fqcn] ?? null;
                if ($file !== null && is_file($file)) {
                    require_once $file;
                }
            }

            $targetExists = class_exists($fqcn, false)
                || interface_exists($fqcn, false)
                || trait_exists($fqcn, false);
            $aliasExists = class_exists($class, false)
                || interface_exists($class, false)
                || trait_exists($class, false);

            if ($targetExists && !$aliasExists) {
                class_alias($fqcn, $class);
            }
        };

        spl_autoload_register($autoloader);
        $this->autoloader = $autoloader;
    }

    /**
     * Remove the SPL autoloader registered by this aliaser, if any.
     */
    public function unregister(): void
    {
        if ($this->autoloader === null) {
            return;
        }

        spl_autoload_unregister($this->autoloader);
        $this->autoloader = null;
    }

    private function discover(): void
    {
        /** @var array<string,string|null> $candidates */
        $candidates = [];
        /** @var array<string,string> $files */
        $files = [];

        foreach ($this->directories as $directory => $prefix) {
            $baseDir = rtrim($directory, '/\\');
            if ($baseDir === '' || !is_dir($baseDir)) {
                continue;
            }

            $baseLen = strlen($baseDir) + 1;
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($baseDir, FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                if (!$file instanceof SplFileInfo || !$file->isFile() || !str_ends_with($file->getFilename(), '.php')) {
                    continue;
                }

                $pathname = $file->getPathname();
                $relative = substr($pathname, $baseLen, -4);
                if ($relative === '') {
                    continue;
                }

                $segments = explode('/', str_replace('\\', '/', $relative));
                if (!$this->areValidIdentifiers($segments)) {
                    continue;
                }

                $shortName = $segments[array_key_last($segments)];
                $fqcn = $prefix . implode('\\', $segments);
                $files[$fqcn] = $pathname;

                if (!array_key_exists($shortName, $candidates)) {
                    $candidates[$shortName] = $fqcn;
                } elseif ($candidates[$shortName] !== $fqcn) {
                    $candidates[$shortName] = null;
                }
            }
        }

        $resolved = [];
        foreach ($candidates as $shortName => $fqcn) {
            if ($fqcn !== null) {
                $resolved[$shortName] = $fqcn;
            }
        }

        ksort($resolved, SORT_STRING);

        $this->aliases = $resolved;
        $this->files = $files;
    }

    /**
     * @param non-empty-list<string> $segments
     */
    private function areValidIdentifiers(array $segments): bool
    {
        foreach ($segments as $segment) {
            if (preg_match('/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$/', $segment) !== 1) {
                return false;
            }
        }

        return true;
    }
}
