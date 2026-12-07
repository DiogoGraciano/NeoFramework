<?php

declare(strict_types=1);

namespace Diogodg\Neoorm\Migrations\Runner;

/**
 * Resumo de uma chamada a `MigrationRunner::down()`.
 */
final readonly class DownResult
{
    /**
     * @param list<RevertedMigration> $reverted
     * @param list<string>            $remaining tags que continuam aplicadas no banco
     */
    public function __construct(
        public array $reverted,
        public array $remaining = [],
        public bool $dryRun = false,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->reverted === [];
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return array_map(static fn (RevertedMigration $m): string => $m->tag, $this->reverted);
    }

    public function statementCount(): int
    {
        $total = 0;

        foreach ($this->reverted as $migration) {
            $total += count($migration->statements);
        }

        return $total;
    }
}
