<?php

declare(strict_types=1);

namespace NeoFramework\Core\Commands\Migration;

use Ahc\Cli\Input\Command;
use Diogodg\Neoorm\Migrations\Command\Down as RevertMigrations;
use NeoFramework\Core\Commands\Concerns\UsesMigrations;
use NeoFramework\Core\Commands\ExitCode;
use NeoFramework\Core\Events\Events;
use NeoFramework\Core\Events\MigrationReverted;
use NeoFramework\Core\Support\ConsoleOutput;
use Throwable;

/**
 * `migration:down` — reverte migrações aplicadas usando `.down.sql` ou o diff reverso dos snapshots.
 */
class Down extends Command
{
    use UsesMigrations;

    public function __construct()
    {
        parent::__construct('migration:down', 'Revert applied migrations');

        $this->version('2.0')
            ->option('-t --to [tag]', 'Revert down to this migration tag (use "base" to revert all)')
            ->option('-s --step [n]', 'Revert at most this many migrations (default: 1)', 'intval')
            ->option('-d --dry-run', 'Show rollback SQL without executing it')
            ->option('-p --path [path]', 'Override PATH_MIGRATIONS');
    }

    public function execute(?string $to, int|string|null $step, ?bool $dryRun, ?string $path): int
    {
        try {
            $steps = $step === null ? null : (int) $step;
            $result = (new RevertMigrations($this->context($path)))->execute($to, $steps, (bool) $dryRun);

            foreach ($result->reverted as $migration) {
                Events::dispatch(new MigrationReverted($migration->tag, count($migration->statements), (bool) $dryRun, $migration->source));
            }

            if ($dryRun) {
                $output = new ConsoleOutput();

                foreach ($result->reverted as $migration) {
                    foreach ($migration->statements as $statement) {
                        $output->write('  ' . $statement);
                    }
                }
            }

            return ExitCode::OK;
        } catch (Throwable $e) {
            return $this->fail($e, (bool) $this->verbosity);
        }
    }
}
