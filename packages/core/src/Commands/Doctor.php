<?php
declare(strict_types=1);

namespace NeoFramework\Core\Commands;

use Ahc\Cli\Input\Command;
use NeoFramework\Core\Config\ConfigRepository;
use NeoFramework\Core\Runtime\RuntimeDoctor;

/**
 * @property-read bool|null $runtime
 * @property-read bool|null $json
 */
final class Doctor extends Command
{
    public function __construct()
    {
        parent::__construct('doctor', 'Check deployment and persistent-runtime safety');
        $this->option('-r --runtime', 'Run persistent-runtime checks')
            ->option('-j --json', 'Emit stable JSON for automation');
    }

    public function execute(): int
    {
        $root = \NeoFramework\Core\Support\ProjectRoot::path();
        $config = ConfigRepository::fromRoot($root);
        $checks = $this->runtime
            ? RuntimeDoctor::inspect($config, $root)
            : RuntimeDoctor::inspectEnvironment($config, $root);

        if ($this->json) {
            echo json_encode($checks, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
        } else {
            foreach ($checks as $check) {
                echo strtoupper($check['status']) . '  ' . $check['id'] . ' — ' . $check['message'] . PHP_EOL;
            }
        }

        return RuntimeDoctor::hasErrors($checks) ? ExitCode::FAILURE : ExitCode::OK;
    }
}
