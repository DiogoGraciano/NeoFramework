<?php

declare(strict_types=1);

namespace Diogodg\Neoorm\Migrations\Runner;

/**
 * O que uma migração revertida executou.
 */
final readonly class RevertedMigration
{
    /**
     * @param list<string> $statements
     */
    public function __construct(
        public int $index,
        public string $tag,
        public array $statements,
        public string $source = 'snapshot',
    ) {
    }
}
