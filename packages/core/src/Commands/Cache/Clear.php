<?php
declare(strict_types=1);

namespace NeoFramework\Core\Commands\Cache;

use Ahc\Cli\Input\Command;
use Ahc\Cli\Output\Color;
use NeoFramework\Core\Cache as AppCache;
use NeoFramework\Core\Commands\ExitCode;
use NeoFramework\Core\Config\ConfigRepository;
use NeoFramework\Core\Events\ListenerCache;
use NeoFramework\Core\Http\DtoCache;
use NeoFramework\Core\RouteCache;
use NeoFramework\Core\Support\ProjectRoot;
use Throwable;

final class Clear extends Command
{
    public function __construct()
    {
        parent::__construct('cache:clear', 'Clear runtime caches (templates, container, profiler, app cache)');
        $this->option('-a --all', 'Also remove compiled config, route, event and DTO caches');
    }

    public function execute(?bool $all = false): int
    {
        $color = new Color();

        try {
            $root = rtrim(ProjectRoot::path(), '/\\');
            $cacheDir = $root . DIRECTORY_SEPARATOR . 'Cache';

            foreach (['container', 'templates', 'profiler'] as $subdir) {
                self::removeDirectory($cacheDir . DIRECTORY_SEPARATOR . $subdir);
            }

            try {
                (new AppCache())->clear();
            } catch (Throwable) {
                // O cache da aplicação pode depender de Redis offline; os diretórios locais já foram limpos.
            }

            if ($all) {
                (new ConfigRepository($root, [], false))->clearCache();
                RouteCache::clear();
                ListenerCache::clear();
                DtoCache::clear();
            }

            echo $color->ok('Caches cleared.' . PHP_EOL);

            return ExitCode::OK;
        } catch (Throwable $error) {
            echo $color->error($error->getMessage() . PHP_EOL);

            return ExitCode::FAILURE;
        }
    }

    private static function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
    }
}
