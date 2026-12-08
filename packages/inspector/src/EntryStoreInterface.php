<?php
declare(strict_types=1);

namespace NeoFramework\Inspector;

interface EntryStoreInterface
{
    public function record(InspectorEntry $entry): void;

    /**
     * @return list<InspectorEntry>
     */
    public function recent(?EntryType $type = null, int $limit = 50, ?string $tag = null): array;

    /**
     * @return list<InspectorEntry>
     */
    public function byBatch(string $batchId): array;

    public function find(string $id): ?InspectorEntry;

    public function prune(int $olderThanTimestamp): int;

    public function clear(): void;
}
