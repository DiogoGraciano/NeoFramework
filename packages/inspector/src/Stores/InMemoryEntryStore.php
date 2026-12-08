<?php
declare(strict_types=1);

namespace NeoFramework\Inspector\Stores;

use InvalidArgumentException;
use NeoFramework\Inspector\EntryStoreInterface;
use NeoFramework\Inspector\EntryType;
use NeoFramework\Inspector\InspectorEntry;

final class InMemoryEntryStore implements EntryStoreInterface
{
    private const string KEY_PREFIX = '#';

    /** @var array<string,InspectorEntry> */
    private array $entries = [];

    public function __construct(private readonly ?int $maxEntries = null)
    {
        if ($this->maxEntries !== null && $this->maxEntries < 1) {
            throw new InvalidArgumentException('Max entries must be at least 1.');
        }
    }

    public function record(InspectorEntry $entry): void
    {
        $key = self::KEY_PREFIX . $entry->id;
        if (array_key_exists($key, $this->entries)) {
            unset($this->entries[$key]);
        }

        $this->entries[$key] = $entry;

        if ($this->maxEntries !== null) {
            while (count($this->entries) > $this->maxEntries) {
                $firstKey = array_key_first($this->entries);
                if ($firstKey === null) {
                    break;
                }
                unset($this->entries[$firstKey]);
            }
        }
    }

    public function recent(?EntryType $type = null, int $limit = 50, ?string $tag = null): array
    {
        return EntryQuery::recent(array_values($this->entries), $type, $limit, $tag);
    }

    public function byBatch(string $batchId): array
    {
        return EntryQuery::byBatch(array_values($this->entries), $batchId);
    }

    public function find(string $id): ?InspectorEntry
    {
        return $this->entries[self::KEY_PREFIX . $id] ?? null;
    }

    public function prune(int $olderThanTimestamp): int
    {
        $cutoff = (float) $olderThanTimestamp;
        $removed = 0;

        foreach ($this->entries as $id => $entry) {
            if ($entry->recordedAt < $cutoff) {
                unset($this->entries[$id]);
                $removed++;
            }
        }

        return $removed;
    }

    public function clear(): void
    {
        $this->entries = [];
    }
}
