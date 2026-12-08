<?php
declare(strict_types=1);

namespace NeoFramework\Search;

use InvalidArgumentException;

/**
 * Resultado paginado de uma consulta de busca com facetas e tempo de processamento.
 */
final readonly class SearchResult
{
    /**
     * @param list<array<string, mixed>> $hits
     * @param array<string, array<string, int>> $facets
     */
    public function __construct(
        public array $hits = [],
        public int $total = 0,
        public int $page = 1,
        public int $perPage = 20,
        public array $facets = [],
        public float $processingTimeMs = 0.0,
    ) {
        if ($this->total < 0) {
            throw new InvalidArgumentException('Total search hits cannot be negative.');
        }

        if ($this->page < 1) {
            throw new InvalidArgumentException('Result page must be at least 1.');
        }

        if ($this->perPage < 1) {
            throw new InvalidArgumentException('Result perPage must be at least 1.');
        }

        if ($this->processingTimeMs < 0.0) {
            throw new InvalidArgumentException('Processing time cannot be negative.');
        }
    }

    public function lastPage(): int
    {
        return max(1, (int) ceil($this->total / $this->perPage));
    }

    public function isEmpty(): bool
    {
        return $this->hits === [];
    }
}
