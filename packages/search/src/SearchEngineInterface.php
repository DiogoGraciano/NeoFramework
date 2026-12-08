<?php
declare(strict_types=1);

namespace NeoFramework\Search;

/**
 * Contrato comum para drivers de indexação e busca full-text.
 */
interface SearchEngineInterface
{
    /**
     * @param array<array-key, SearchDocument> $documents
     */
    public function index(string $index, array $documents): void;

    /**
     * @param array<array-key, string> $ids
     */
    public function delete(string $index, array $ids): void;

    public function flush(string $index): void;

    public function search(string $index, SearchQuery $query): SearchResult;
}
