<?php
declare(strict_types=1);

namespace NeoFramework\QueueDatabase\Stores;

use NeoFramework\QueueDatabase\BatchState;
use NeoFramework\QueueDatabase\BatchStoreInterface;

final class InMemoryBatchStore implements BatchStoreInterface
{
    /** @var array<string, BatchState> */
    private array $batches = [];

    public function create(BatchState $state): void
    {
        $this->batches[$state->id] = $state;
    }

    public function find(string $id): ?BatchState
    {
        return $this->batches[$id] ?? null;
    }

    public function recordSuccess(string $id): ?BatchState
    {
        $current = $this->batches[$id] ?? null;
        if ($current === null) {
            return null;
        }

        $updated = new BatchState(
            id: $current->id,
            name: $current->name,
            totalJobs: $current->totalJobs,
            pendingJobs: max(0, $current->pendingJobs - 1),
            failedJobs: $current->failedJobs,
            cancelled: $current->cancelled,
            allowFailures: $current->allowFailures,
            createdAt: $current->createdAt,
            finishedAt: $current->finishedAt,
        );

        $this->batches[$id] = $updated;

        return $updated;
    }

    public function recordFailure(string $id): ?BatchState
    {
        $current = $this->batches[$id] ?? null;
        if ($current === null) {
            return null;
        }

        $updated = new BatchState(
            id: $current->id,
            name: $current->name,
            totalJobs: $current->totalJobs,
            pendingJobs: max(0, $current->pendingJobs - 1),
            failedJobs: $current->failedJobs + 1,
            cancelled: $current->cancelled,
            allowFailures: $current->allowFailures,
            createdAt: $current->createdAt,
            finishedAt: $current->finishedAt,
        );

        $this->batches[$id] = $updated;

        return $updated;
    }

    public function cancel(string $id): void
    {
        $current = $this->batches[$id] ?? null;
        if ($current === null) {
            return;
        }

        $this->batches[$id] = new BatchState(
            id: $current->id,
            name: $current->name,
            totalJobs: $current->totalJobs,
            pendingJobs: $current->pendingJobs,
            failedJobs: $current->failedJobs,
            cancelled: true,
            allowFailures: $current->allowFailures,
            createdAt: $current->createdAt,
            finishedAt: $current->finishedAt,
        );
    }

    public function markFinished(string $id, int $timestamp): void
    {
        $current = $this->batches[$id] ?? null;
        if ($current === null) {
            return;
        }

        $this->batches[$id] = new BatchState(
            id: $current->id,
            name: $current->name,
            totalJobs: $current->totalJobs,
            pendingJobs: $current->pendingJobs,
            failedJobs: $current->failedJobs,
            cancelled: $current->cancelled,
            allowFailures: $current->allowFailures,
            createdAt: $current->createdAt,
            finishedAt: $current->finishedAt ?? $timestamp,
        );
    }
}
