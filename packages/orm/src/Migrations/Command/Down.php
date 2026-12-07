<?php

declare(strict_types=1);

namespace Diogodg\Neoorm\Migrations\Command;

use Diogodg\Neoorm\Migrations\Runner\DownResult;

/**
 * Reverte migrações aplicadas.
 */
final class Down
{
    public function __construct(private readonly MigrationContext $context)
    {
    }

    public function execute(?string $to = null, ?int $step = null, bool $dryRun = false): DownResult
    {
        $result = $this->context->runner()->down($to, $step, $dryRun);

        if ($result->isEmpty()) {
            $this->context->output->write('Nada a reverter: nenhuma migração aplicada selecionada.');

            return $result;
        }

        $verb = $dryRun ? 'reverteria' : 'reverteu';

        $this->context->output->success(sprintf(
            '%s %d migração(ões), %d statement(s): %s',
            ucfirst($verb),
            count($result->reverted),
            $result->statementCount(),
            implode(', ', $result->tags()),
        ));

        if ($result->remaining !== []) {
            $this->context->output->write('Permanecem aplicadas: ' . implode(', ', $result->remaining));
        }

        return $result;
    }
}
