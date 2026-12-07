<?php

declare(strict_types=1);

namespace NeoFramework\Core\Events;

/** Uma migração foi revertida por `migration:down`. Em `--dry-run`, teria sido. */
final readonly class MigrationReverted
{
    public function __construct(
        public string $tag,
        public int $statementCount,
        public bool $dryRun,
        public string $source = 'snapshot',
    ) {
    }
}
