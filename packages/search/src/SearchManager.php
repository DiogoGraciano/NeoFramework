<?php
declare(strict_types=1);

namespace NeoFramework\Search;

use InvalidArgumentException;
use NeoFramework\Core\Jobs\Entity\JobEntity;
use NeoFramework\Core\Jobs\Interfaces\Client;
use NeoFramework\Search\Jobs\DeleteDocumentJob;
use NeoFramework\Search\Jobs\IndexDocumentJob;

/**
 * Gerenciador central de engines de busca com indexação síncrona ou assíncrona via fila.
 */
final class SearchManager
{
    /** @var array<string, SearchEngineInterface> */
    private array $engines = [];

    private ?string $defaultEngine = null;

    /**
     * @param array<string, SearchEngineInterface> $engines
     */
    public function __construct(
        array $engines = [],
        ?string $default = null,
        private readonly ?Client $queue = null,
        private readonly bool $queueAsync = false,
        private readonly string $queueName = 'default',
    ) {
        if (trim($this->queueName) === '') {
            throw new InvalidArgumentException('Search queue name cannot be empty.');
        }

        if ($this->queueAsync && $this->queue === null) {
            throw new InvalidArgumentException('Cannot enable queueAsync mode without a queue client.');
        }

        foreach ($engines as $name => $engine) {
            $this->registerEngine($name, $engine);
        }

        if ($default !== null) {
            $this->setDefault($default);
        }
    }

    public function registerEngine(string $name, SearchEngineInterface $engine, bool $default = false): self
    {
        if (trim($name) === '') {
            throw new InvalidArgumentException('Search engine name cannot be empty.');
        }

        $this->engines[$name] = $engine;

        if ($default || $this->defaultEngine === null) {
            $this->defaultEngine = $name;
        }

        return $this;
    }

    public function setDefault(string $name): self
    {
        if (!isset($this->engines[$name])) {
            throw new SearchException("Search engine '{$name}' is not registered.");
        }

        $this->defaultEngine = $name;

        return $this;
    }

    public function hasEngine(string $name): bool
    {
        return isset($this->engines[$name]);
    }

    public function engine(?string $name = null): SearchEngineInterface
    {
        $resolved = $name ?? $this->defaultEngine;
        if ($resolved === null) {
            throw new SearchException('No default search engine has been registered.');
        }

        if (!isset($this->engines[$resolved])) {
            throw new SearchException("Search engine '{$resolved}' is not registered.");
        }

        return $this->engines[$resolved];
    }

    public function default(): SearchEngineInterface
    {
        return $this->engine(null);
    }

    public function index(SearchableInterface|SearchDocument ...$items): void
    {
        $this->indexOn(null, ...$items);
    }

    public function indexOn(?string $engine, SearchableInterface|SearchDocument ...$items): void
    {
        if ($items === []) {
            return;
        }

        /** @var array<string, list<SearchDocument>> $grouped */
        $grouped = [];
        foreach ($items as $item) {
            $document = $item instanceof SearchableInterface
                ? SearchDocument::fromSearchable($item)
                : $item;
            $grouped[$document->index][] = $document;
        }

        if ($this->shouldQueue()) {
            foreach ($grouped as $index => $documents) {
                $payload = array_map(
                    static fn (SearchDocument $doc): array => $doc->toArray(),
                    $documents,
                );

                $this->dispatchJob(IndexDocumentJob::class, [
                    'index' => $index,
                    'documents' => $payload,
                    'engine' => $engine,
                ], $index);
            }

            return;
        }

        $targetEngine = $this->engine($engine);
        foreach ($grouped as $index => $documents) {
            $targetEngine->index($index, $documents);
        }
    }

    public function delete(SearchableInterface|SearchDocument ...$items): void
    {
        if ($items === []) {
            return;
        }

        /** @var array<string, list<string>> $grouped */
        $grouped = [];
        foreach ($items as $item) {
            $index = $item instanceof SearchableInterface ? $item->searchIndex() : $item->index;
            $id = $item instanceof SearchableInterface ? $item->searchId() : $item->id;

            if (trim($index) === '' || trim($id) === '') {
                throw new InvalidArgumentException('Search document index and ID cannot be empty.');
            }

            $grouped[$index][] = $id;
        }

        foreach ($grouped as $index => $ids) {
            $this->deleteIds($index, array_values(array_unique($ids)));
        }
    }

    /**
     * @param array<array-key, string> $ids
     */
    public function deleteIds(string $index, array $ids, ?string $engine = null): void
    {
        if (trim($index) === '') {
            throw new InvalidArgumentException('Search index name cannot be empty.');
        }

        if ($ids === []) {
            return;
        }

        $normalizedIds = [];
        foreach ($ids as $id) {
            if (trim($id) === '') {
                throw new InvalidArgumentException('Document ID for deletion cannot be empty.');
            }

            $normalizedIds[] = $id;
        }

        if ($this->shouldQueue()) {
            $this->dispatchJob(DeleteDocumentJob::class, [
                'index' => $index,
                'ids' => $normalizedIds,
                'engine' => $engine,
            ], $index);

            return;
        }

        $this->engine($engine)->delete($index, $normalizedIds);
    }

    public function flush(string $index, ?string $engine = null): void
    {
        $this->engine($engine)->flush($index);
    }

    public function search(string $index, SearchQuery $query, ?string $engine = null): SearchResult
    {
        return $this->engine($engine)->search($index, $query);
    }

    private function shouldQueue(): bool
    {
        return $this->queueAsync && $this->queue !== null;
    }

    /**
     * @param array<string, mixed> $args
     */
    private function dispatchJob(string $jobClass, array $args, string $index): void
    {
        $queue = $this->queue;
        if ($queue === null) {
            throw new SearchException('Queue client is required for asynchronous search indexing.');
        }

        $job = new JobEntity($jobClass, $args);
        if (!$queue->enqueue($job, $this->queueName)) {
            throw new SearchException("Failed to enqueue {$jobClass} for index '{$index}' on queue '{$this->queueName}'.");
        }
    }
}
