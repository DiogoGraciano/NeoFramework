<?php
declare(strict_types=1);

namespace NeoFramework\Tinker;

interface ShellInterface
{
    /**
     * Execute a single code snippet or launch an interactive REPL session.
     *
     * @param array<string,mixed> $variables
     */
    public function run(array $variables, ?string $execute = null): int;
}
