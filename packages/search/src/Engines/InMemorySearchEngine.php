<?php
declare(strict_types=1);

namespace NeoFramework\Search\Engines;

use InvalidArgumentException;
use NeoFramework\Search\SearchEngineInterface;
use NeoFramework\Search\SearchQuery;
use NeoFramework\Search\SearchResult;

/**
 * Engine de busca em memória com tokenização case-insensitive, relevância, filtros e facetas.
 */
final class InMemorySearchEngine implements SearchEngineInterface
{
    /** @var array<string, array<string, array<string, mixed>>> */
    private array $indexes = [];

    public function index(string $index, array $documents): void
    {
        LocalSearchHelper::assertValidIndex($index);

        if (!isset($this->indexes[$index])) {
            $this->indexes[$index] = [];
        }

        foreach ($documents as $document) {
            $this->indexes[$index][$document->id] = array_merge(
                $document->attributes,
                ['id' => $document->id],
            );
        }
    }

    public function delete(string $index, array $ids): void
    {
        LocalSearchHelper::assertValidIndex($index);

        foreach ($ids as $id) {
            if (trim($id) === '') {
                throw new InvalidArgumentException('Document ID for deletion cannot be empty.');
            }

            unset($this->indexes[$index][$id]);
        }
    }

    public function flush(string $index): void
    {
        LocalSearchHelper::assertValidIndex($index);
        unset($this->indexes[$index]);
    }

    public function search(string $index, SearchQuery $query): SearchResult
    {
        LocalSearchHelper::assertValidIndex($index);
        $startedAt = (float) hrtime(true);
        $records = $this->indexes[$index] ?? [];

        return LocalSearchHelper::executeQuery($records, $query, $startedAt);
    }
}
