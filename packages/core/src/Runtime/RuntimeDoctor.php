<?php
declare(strict_types=1);

namespace NeoFramework\Core\Runtime;

use NeoFramework\Core\Config\CacheConfig;
use NeoFramework\Core\Config\ConfigRepositoryInterface;
use NeoFramework\Core\Config\ConfigValidator;
use NeoFramework\Core\Config\LoggingConfig;
use NeoFramework\Core\Config\RuntimeConfig;
use NeoFramework\Core\Http\ResettableInterface;

/** Verificações sem efeito colateral para ambiente e runtimes persistentes. */
final class RuntimeDoctor
{
    /**
     * Diagnóstico geral do projeto (sem exigir runtime persistente).
     *
     * @return list<array{id:string,status:'ok'|'warning'|'error',message:string}>
     */
    public static function inspectEnvironment(ConfigRepositoryInterface $config, string $root): array
    {
        $rootDir = rtrim($root, '/\\');
        $checks = [
            self::phpVersion(),
            self::phpExtensions(),
            self::configValidation($config),
            self::envFile($rootDir),
            self::logTarget($config, $root),
            self::cacheTarget($config, $root),
            self::cachesStatus($rootDir),
            self::viteStatus($rootDir),
        ];

        return $checks;
    }

    /**
     * @return list<array{id:string,status:'ok'|'warning'|'error',message:string}>
     */
    public static function inspect(ConfigRepositoryInterface $config, string $root): array
    {
        $checks = [self::phpVersion(), self::logTarget($config, $root), self::cacheTarget($config, $root)];

        foreach (RuntimeConfig::from($config)->statefulServices as $service) {
            $checks[] = self::statefulService($service);
        }

        $checks[] = function_exists('frankenphp_handle_request')
            ? self::check('frankenphp', 'ok', 'FrankenPHP worker API detected.')
            : self::check('frankenphp', 'warning', 'FrankenPHP worker API not detected; this is expected outside a FrankenPHP worker.');

        return $checks;
    }

    /** @return array{id:string,status:'ok'|'warning'|'error',message:string} */
    private static function phpExtensions(): array
    {
        $required = ['pdo', 'json', 'mbstring', 'intl', 'openssl', 'fileinfo'];
        $missing = array_values(array_filter($required, static fn (string $ext): bool => !extension_loaded($ext)));

        return $missing === []
            ? self::check('extensions', 'ok', 'All required PHP extensions are loaded.')
            : self::check('extensions', 'error', 'Missing required PHP extensions: ' . implode(', ', $missing));
    }

    /** @return array{id:string,status:'ok'|'warning'|'error',message:string} */
    private static function configValidation(ConfigRepositoryInterface $config): array
    {
        try {
            ConfigValidator::validate($config->all());

            return self::check('config', 'ok', 'Configuration domains validated.');
        } catch (\Throwable $e) {
            return self::check('config', 'error', 'Invalid configuration: ' . $e->getMessage());
        }
    }

    /** @return array{id:string,status:'ok'|'warning'|'error',message:string} */
    private static function envFile(string $rootDir): array
    {
        $path = $rootDir . DIRECTORY_SEPARATOR . '.env';

        return is_file($path)
            ? self::check('env', 'ok', '.env file present.')
            : self::check('env', 'warning', '.env file not found (environment variables must be provided externally).');
    }

    /** @return array{id:string,status:'ok'|'warning'|'error',message:string} */
    private static function cachesStatus(string $rootDir): array
    {
        $cacheDir = $rootDir . DIRECTORY_SEPARATOR . 'Cache';
        $present = [];
        foreach (['config' => 'config.php', 'routes' => 'routes.php', 'events' => 'events.php', 'dto' => 'dto.php'] as $name => $file) {
            if (is_file($cacheDir . DIRECTORY_SEPARATOR . $file)) {
                $present[] = $name;
            }
        }

        return $present === []
            ? self::check('compiled_caches', 'ok', 'No compiled caches active (development mode).')
            : self::check('compiled_caches', 'ok', 'Compiled caches active: ' . implode(', ', $present) . '.');
    }

    /** @return array{id:string,status:'ok'|'warning'|'error',message:string} */
    private static function viteStatus(string $rootDir): array
    {
        $hot = $rootDir . DIRECTORY_SEPARATOR . 'hot';
        $manifest = $rootDir . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'build' . DIRECTORY_SEPARATOR . 'manifest.json';

        if (is_file($hot)) {
            return self::check('vite', 'ok', 'Vite dev server hot file detected.');
        }

        if (is_file($manifest)) {
            return self::check('vite', 'ok', 'Vite build manifest present.');
        }

        return self::check('vite', 'warning', 'Neither Vite hot file nor build manifest found.');
    }

    /** @param list<array{id:string,status:string,message:string}> $checks */
    public static function hasErrors(array $checks): bool
    {
        return in_array('error', array_column($checks, 'status'), true);
    }

    /** @return array{id:string,status:'ok'|'warning'|'error',message:string} */
    private static function phpVersion(): array
    {
        return version_compare(PHP_VERSION, '8.4.0', '>=')
            ? self::check('php', 'ok', 'PHP ' . PHP_VERSION . ' meets the required version.')
            : self::check('php', 'error', 'PHP 8.4 or newer is required for persistent runtimes.');
    }

    /** @return array{id:string,status:'ok'|'warning'|'error',message:string} */
    private static function logTarget(ConfigRepositoryInterface $config, string $root): array
    {
        $logging = LoggingConfig::from($config);
        if ($logging->stream !== 'file') return self::check('logging', 'ok', 'Logging uses ' . $logging->stream . '.');

        $path = str_starts_with($logging->path, '/') ? $logging->path : rtrim($root, '/\\') . DIRECTORY_SEPARATOR . $logging->path;
        $writable = is_file($path) ? is_writable($path) : is_dir(dirname($path)) && is_writable(dirname($path));

        return $writable
            ? self::check('logging', 'ok', "Log target is writable: {$path}")
            : self::check('logging', 'error', "Log target is not writable: {$path}");
    }

    /** @return array{id:string,status:'ok'|'warning'|'error',message:string} */
    private static function cacheTarget(ConfigRepositoryInterface $config, string $root): array
    {
        $cache = CacheConfig::from($config);
        if ($cache->adapter !== 'filesystem') return self::check('cache', 'ok', 'Cache adapter is ' . $cache->adapter . '.');

        $path = rtrim($root, '/\\') . DIRECTORY_SEPARATOR . 'Cache';
        $writable = is_dir($path) ? is_writable($path) : is_writable(dirname($path));

        return $writable
            ? self::check('cache', 'ok', "Cache directory is writable: {$path}")
            : self::check('cache', 'error', "Cache directory is not writable: {$path}");
    }

    /** @return array{id:string,status:'ok'|'warning'|'error',message:string} */
    private static function statefulService(string $service): array
    {
        $id = 'service:' . $service;
        if (!class_exists($service)) return self::check($id, 'error', "Stateful service class does not exist: {$service}");
        if (!is_subclass_of($service, ResettableInterface::class)) return self::check($id, 'error', "Stateful service must implement " . ResettableInterface::class . ": {$service}");

        return self::check($id, 'ok', "Stateful service is resettable: {$service}");
    }

    /** @return array{id:string,status:'ok'|'warning'|'error',message:string} */
    private static function check(string $id, string $status, string $message): array
    {
        return ['id' => $id, 'status' => $status, 'message' => $message];
    }
}
