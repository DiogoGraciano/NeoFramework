<?php
declare(strict_types=1);

namespace NeoFramework\Inspector\Stores;

use InvalidArgumentException;
use NeoFramework\Inspector\EntryType;
use NeoFramework\Inspector\InspectorEntry;

/**
 * Shared filtering and deterministic ordering helpers for non-SQL entry stores.
 *
 * @internal
 */
final class EntryQuery
{
    private function __construct()
    {
    }

    /**
     * @param  list<InspectorEntry> $entries
     * @return list<InspectorEntry>
     */
    public static function recent(array $entries, ?EntryType $type, int $limit, ?string $tag): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Limit must be at least 1.');
        }

        $indexed = [];
        foreach ($entries as $seq => $entry) {
            if ($type !== null && $entry->type !== $type) {
                continue;
            }

            if ($tag !== null && !in_array($tag, $entry->tags, true)) {
                continue;
            }

            $indexed[] = ['entry' => $entry, 'seq' => $seq];
        }

        usort(
            $indexed,
            static fn (array $a, array $b): int => [$b['entry']->recordedAt, $b['seq']] <=> [$a['entry']->recordedAt, $a['seq']],
        );

        $result = [];
        foreach (array_slice($indexed, 0, $limit) as $item) {
            $result[] = $item['entry'];
        }

        return $result;
    }

    /**
     * @param  list<InspectorEntry> $entries
     * @return list<InspectorEntry>
     */
    public static function byBatch(array $entries, string $batchId): array
    {
        $indexed = [];
        foreach ($entries as $seq => $entry) {
            if ($entry->batchId !== $batchId) {
                continue;
            }

            $indexed[] = ['entry' => $entry, 'seq' => $seq];
        }

        usort(
            $indexed,
            static fn (array $a, array $b): int => [$a['entry']->recordedAt, $a['seq']] <=> [$b['entry']->recordedAt, $b['seq']],
        );

        return array_map(static fn (array $item): InspectorEntry => $item['entry'], $indexed);
    }
}
