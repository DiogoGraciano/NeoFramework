<?php
declare(strict_types=1);

namespace NeoFramework\Inspector;

use InvalidArgumentException;

/**
 * Computes Pulse-style aggregate operational metrics from an EntryStoreInterface.
 */
final readonly class MetricsAggregator
{
    public function __construct(
        private EntryStoreInterface $store,
        private int $sampleLimit = 5000,
        private int $topLimit = 10,
        private float $slowQueryThresholdMs = 100.0,
    ) {
        if ($this->sampleLimit < 1) {
            throw new InvalidArgumentException('Sample limit must be at least 1.');
        }

        if ($this->topLimit < 1) {
            throw new InvalidArgumentException('Top limit must be at least 1.');
        }

        if ($this->slowQueryThresholdMs < 0.0) {
            throw new InvalidArgumentException('Slow query threshold must be non-negative.');
        }
    }

    public function aggregate(?int $sinceTimestamp = null): MetricsSnapshot
    {
        $requests = $this->deduplicateRequests($this->fetchType(EntryType::Request, $sinceTimestamp));
        $queries = $this->fetchType(EntryType::Query, $sinceTimestamp);
        $cacheEntries = $this->fetchType(EntryType::Cache, $sinceTimestamp);
        $jobs = $this->fetchType(EntryType::Job, $sinceTimestamp);
        $exceptions = $this->fetchType(EntryType::Exception, $sinceTimestamp);

        $totalRequests = count($requests);
        $errorCount = 0;
        $durations = [];

        foreach ($requests as $entry) {
            if (self::isErrorRequest($entry)) {
                $errorCount++;
            }

            if ($entry->durationMs !== null) {
                $durations[] = $entry->durationMs;
            }
        }

        sort($durations);

        $errorRatePercent = $totalRequests > 0
            ? round(($errorCount / $totalRequests) * 100, 2)
            : 0.0;

        $slowRoutes = $this->summarizeSlowEntries(array_values(array_filter(
            $requests,
            static fn (InspectorEntry $entry): bool => $entry->durationMs !== null,
        )));

        $slowQueryEntries = array_values(array_filter(
            $queries,
            fn (InspectorEntry $entry): bool => in_array('slow', $entry->tags, true)
                || ($entry->durationMs !== null && $entry->durationMs >= $this->slowQueryThresholdMs),
        ));
        $slowQueries = $this->summarizeSlowEntries($slowQueryEntries);

        $cacheHits = 0;
        $cacheMisses = 0;
        foreach ($cacheEntries as $entry) {
            if (self::isCacheHit($entry)) {
                $cacheHits++;
            } else {
                $cacheMisses++;
            }
        }

        $totalCache = $cacheHits + $cacheMisses;
        $cacheHitRatioPercent = $totalCache > 0
            ? round(($cacheHits / $totalCache) * 100, 2)
            : 0.0;

        $failedJobs = 0;
        foreach ($jobs as $entry) {
            if ($entry->status === 'failed' || in_array('failed', $entry->tags, true)) {
                $failedJobs++;
            }
        }

        $recentExceptions = [];
        foreach (array_slice($exceptions, 0, $this->topLimit) as $entry) {
            $recentExceptions[] = [
                'id' => $entry->id,
                'batchId' => $entry->batchId,
                'summary' => $entry->summary,
                'status' => $entry->status,
                'recordedAt' => $entry->recordedAt,
            ];
        }

        return new MetricsSnapshot(
            totalRequests: $totalRequests,
            errorCount: $errorCount,
            errorRatePercent: $errorRatePercent,
            p50Ms: self::percentile($durations, 0.50),
            p95Ms: self::percentile($durations, 0.95),
            p99Ms: self::percentile($durations, 0.99),
            slowRoutes: $slowRoutes,
            slowQueries: $slowQueries,
            cacheHits: $cacheHits,
            cacheMisses: $cacheMisses,
            cacheHitRatioPercent: $cacheHitRatioPercent,
            failedJobs: $failedJobs,
            recentExceptions: $recentExceptions,
        );
    }

    /**
     * @return list<InspectorEntry>
     */
    private function fetchType(EntryType $type, ?int $sinceTimestamp): array
    {
        $entries = $this->store->recent($type, $this->sampleLimit);
        if ($sinceTimestamp === null) {
            return $entries;
        }

        $cutoff = (float) $sinceTimestamp;

        return array_values(array_filter(
            $entries,
            static fn (InspectorEntry $entry): bool => $entry->recordedAt >= $cutoff,
        ));
    }

    /**
     * Avoid double-counting RequestReceived when a completed ResponseCreated entry exists for the same batch.
     *
     * @param  list<InspectorEntry> $requests
     * @return list<InspectorEntry>
     */
    private function deduplicateRequests(array $requests): array
    {
        $completedBatches = [];
        foreach ($requests as $entry) {
            if ($entry->status !== 'received' || $entry->durationMs !== null) {
                $completedBatches[$entry->batchId] = true;
            }
        }

        return array_values(array_filter(
            $requests,
            static fn (InspectorEntry $entry): bool => !(
                $entry->status === 'received'
                && $entry->durationMs === null
                && isset($completedBatches[$entry->batchId])
            ),
        ));
    }

    /**
     * @param  list<InspectorEntry>                                                            $entries
     * @return list<array{summary:string,count:int,avgDurationMs:float,maxDurationMs:float}>
     */
    private function summarizeSlowEntries(array $entries): array
    {
        /** @var array<string,array{count:int,sum:float,max:float}> $grouped */
        $grouped = [];

        foreach ($entries as $entry) {
            if ($entry->durationMs === null) {
                continue;
            }

            $key = $entry->summary;
            if (!isset($grouped[$key])) {
                $grouped[$key] = ['count' => 0, 'sum' => 0.0, 'max' => 0.0];
            }

            $grouped[$key]['count']++;
            $grouped[$key]['sum'] += $entry->durationMs;
            if ($entry->durationMs > $grouped[$key]['max']) {
                $grouped[$key]['max'] = $entry->durationMs;
            }
        }

        $rows = [];
        foreach ($grouped as $summary => $stats) {
            $rows[] = [
                'summary' => $summary,
                'count' => $stats['count'],
                'avgDurationMs' => round($stats['sum'] / $stats['count'], 2),
                'maxDurationMs' => round($stats['max'], 2),
            ];
        }

        usort(
            $rows,
            static fn (array $a, array $b): int => [$b['maxDurationMs'], $b['avgDurationMs']] <=> [$a['maxDurationMs'], $a['avgDurationMs']],
        );

        return array_slice($rows, 0, $this->topLimit);
    }

    /**
     * @param list<float> $sortedValues
     */
    private static function percentile(array $sortedValues, float $percentile): float
    {
        $count = count($sortedValues);
        if ($count === 0) {
            return 0.0;
        }

        $index = (int) ceil($percentile * $count) - 1;
        $index = max(0, min($count - 1, $index));

        return round($sortedValues[$index], 2);
    }

    private static function isErrorRequest(InspectorEntry $entry): bool
    {
        if (in_array('error', $entry->tags, true)) {
            return true;
        }

        if ($entry->status === 'error' || $entry->status === 'failed') {
            return true;
        }

        if ($entry->status !== null && ctype_digit($entry->status)) {
            return (int) $entry->status >= 500;
        }

        return false;
    }

    private static function isCacheHit(InspectorEntry $entry): bool
    {
        if ($entry->status === 'hit' || in_array('hit', $entry->tags, true)) {
            return true;
        }

        return ($entry->payload['hit'] ?? null) === true;
    }
}
