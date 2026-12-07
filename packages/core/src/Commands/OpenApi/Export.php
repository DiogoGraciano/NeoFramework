<?php
declare(strict_types=1);

namespace NeoFramework\Core\Commands\OpenApi;

use Ahc\Cli\Input\Command;
use Ahc\Cli\Output\Color;
use NeoFramework\Core\Commands\ExitCode;
use NeoFramework\Core\Config;
use NeoFramework\Core\OpenApi\OpenApiGenerator;
use NeoFramework\Core\OpenApi\OpenApiInfo;
use NeoFramework\Core\RouteCache;
use Throwable;

/**
 * Exports an OpenAPI 3.1 JSON document from the application's routes and DTO metadata.
 *
 * @property-read string|null $output
 * @property-read string|null $title
 * @property-read string|null $apiVersion
 * @property-read string|null $server
 * @property-read string|null $prefix
 */
final class Export extends Command
{
    public function __construct()
    {
        parent::__construct('openapi:export', 'Generate an OpenAPI 3.1 specification from routes and DTO metadata');

        $this->option('-o --output [file]', 'Write the JSON document to a file instead of stdout')
            ->option('-t --title [title]', 'API title (default: NeoFramework API)')
            ->option('--api-version [version]', 'API version (default: 1.0.0)')
            ->option('-s --server [url]', 'Server base URL (defaults to app.url when configured)')
            ->option('-p --prefix [prefix]', 'Only include routes starting with this path prefix')
            ->version('1.0');
    }

    public function execute(): int
    {
        $color = new Color();

        try {
            $routes = RouteCache::collection();
            $serverUrl = is_string($this->server) && $this->server !== ''
                ? $this->server
                : (string) Config::get('app.url', '');

            $servers = $serverUrl !== '' ? [['url' => rtrim($serverUrl, '/')]] : [];
            $info = new OpenApiInfo(
                title: is_string($this->title) && $this->title !== '' ? $this->title : 'NeoFramework API',
                version: is_string($this->apiVersion) && $this->apiVersion !== '' ? $this->apiVersion : '1.0.0',
                servers: $servers,
            );

            $prefix = is_string($this->prefix) && $this->prefix !== '' ? $this->prefix : null;
            $json = (new OpenApiGenerator())->toJson($routes, $info, $prefix, true);

            if (is_string($this->output) && $this->output !== '') {
                $dir = dirname($this->output);
                if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                    throw new \RuntimeException("Unable to create directory: {$dir}");
                }
                if (@file_put_contents($this->output, $json . PHP_EOL) === false) {
                    throw new \RuntimeException("Unable to write OpenAPI file: {$this->output}");
                }
                echo $color->ok("OpenAPI 3.1 specification written to {$this->output}" . PHP_EOL);

                return ExitCode::OK;
            }

            echo $json . PHP_EOL;

            return ExitCode::OK;
        } catch (Throwable $e) {
            fwrite(STDERR, $color->error($e->getMessage() . PHP_EOL));

            return ExitCode::FAILURE;
        }
    }
}
