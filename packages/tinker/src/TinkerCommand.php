<?php
declare(strict_types=1);

namespace NeoFramework\Tinker;

use Ahc\Cli\Input\Command;
use NeoFramework\Core\Commands\ExitCode;

/**
 * CLI command `neof tinker` that launches an interactive REPL or evaluates a snippet.
 *
 * @property-read string|bool|null $execute
 * @property-read bool|null $alias
 * @property-read bool|null $native
 */
final class TinkerCommand extends Command
{
    public function __construct(
        private readonly ?ShellInterface $shell = null,
        private readonly ?TinkerContext $context = null,
        private readonly ?ClassAliaser $aliaser = null,
    ) {
        parent::__construct('tinker', 'Interact with your application (REPL)');

        $this->option('-e --execute', 'Evaluate a single PHP snippet and exit')
            ->option('--no-alias', 'Disable automatic short class aliasing')
            ->option('--native', 'Force native PHP REPL instead of PsySH');
    }

    public function execute(
        string|bool|null $execute = null,
        ?bool $alias = null,
        ?bool $native = null,
    ): int {
        $executeValue = $execute ?? $this->execute;
        if ($executeValue === true) {
            fwrite(STDERR, "Option '--execute' requires a PHP code snippet." . PHP_EOL);

            return ExitCode::FAILURE;
        }

        $code = is_string($executeValue) ? $executeValue : null;
        $useAlias = $alias ?? ($this->alias ?? true);
        $forceNative = (bool) ($native ?? $this->native ?? false);

        $context = $this->context ?? new TinkerContext();
        $aliaser = $this->aliaser ?? new ClassAliaser();

        if ($useAlias) {
            $aliaser->register();
        }

        try {
            $shell = $this->resolveShell($forceNative);

            return $shell->run($context->variables(), $code);
        } finally {
            if ($useAlias) {
                $aliaser->unregister();
            }
        }
    }

    private function resolveShell(bool $forceNative): ShellInterface
    {
        if ($this->shell !== null) {
            return $this->shell;
        }

        if (!$forceNative && PsyShShell::isAvailable()) {
            return new PsyShShell();
        }

        return new NativePhpShell();
    }
}
