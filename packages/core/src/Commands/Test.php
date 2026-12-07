<?php
declare(strict_types=1);

namespace NeoFramework\Core\Commands;

use Ahc\Cli\Helper\Shell;
use Ahc\Cli\Input\Command;

class Test extends Command
{
    public function __construct()
    {
        parent::__construct('test', 'Wrapper for PHPUnit tests');

        $this->argument('<args...>', 'Argumentos adicionais para o PHPUnit', false);
    }

    public function execute(array $args = []): int
    {
        $phpunitPath = \NeoFramework\Core\Support\ProjectRoot::path() . 'vendor/bin/phpunit';
        $command = escapeshellcmd($phpunitPath);
        if ($args !== []) {
            $command .= ' ' . implode(' ', array_map('escapeshellarg', $args));
        }

        $shell = new Shell($command);
        $shell->execute();

        $output = $shell->getOutput();
        if ($output !== '') {
            echo $output;
        }
        $errorOutput = $shell->getErrorOutput();
        if ($errorOutput !== '') {
            fwrite(STDERR, $errorOutput);
        }

        return $shell->getExitCode() ?? ExitCode::FAILURE;
    }
}
