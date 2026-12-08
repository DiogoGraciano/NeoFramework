<?php
declare(strict_types=1);

namespace NeoFramework\Tinker;

use NeoFramework\Core\Commands\ExitCode;
use RuntimeException;
use Throwable;

/**
 * Optional PsySH REPL driver loaded dynamically when psy/psysh is installed.
 */
final class PsyShShell implements ShellInterface
{
    public static function isAvailable(): bool
    {
        return class_exists('Psy\\Shell') && class_exists('Psy\\Configuration');
    }

    /**
     * @param array<string,mixed> $variables
     */
    public function run(array $variables, ?string $execute = null): int
    {
        if (!self::isAvailable()) {
            throw new RuntimeException('PsySH is not installed. Install psy/psysh or run with --native.');
        }

        $config = $this->instantiate('Psy\\Configuration');
        $shell = $this->instantiate('Psy\\Shell', [$config]);

        $setScope = [$shell, 'setScopeVariables'];
        if (is_callable($setScope)) {
            $setScope($variables);
        }

        if ($execute !== null) {
            return $this->runExecute($shell, $execute);
        }

        $run = [$shell, 'run'];
        if (is_callable($run)) {
            $status = $run();

            return is_int($status) ? $status : ExitCode::OK;
        }

        return ExitCode::OK;
    }

    /**
     * @param list<mixed> $arguments
     */
    private function instantiate(string $className, array $arguments = []): object
    {
        /** @var class-string $resolved */
        $resolved = $className;

        return new $resolved(...$arguments);
    }

    private function runExecute(object $shell, string $execute): int
    {
        $executeFn = [$shell, 'execute'];
        if (!is_callable($executeFn)) {
            throw new RuntimeException('Psy\\Shell::execute() is not available.');
        }

        try {
            $result = $executeFn($execute, true);
        } catch (Throwable $e) {
            $writeException = [$shell, 'writeException'];
            if (is_callable($writeException)) {
                $writeException($e);
            } else {
                fwrite(STDERR, $e::class . ': ' . $e->getMessage() . PHP_EOL);
            }

            return ExitCode::FAILURE;
        }

        if ($result !== null) {
            $writeReturn = [$shell, 'writeReturnValue'];
            if (is_callable($writeReturn)) {
                $writeReturn($result);
            }
        }

        return ExitCode::OK;
    }
}
