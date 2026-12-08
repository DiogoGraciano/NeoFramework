<?php
declare(strict_types=1);

namespace NeoFramework\QueueDatabase;

interface BatchStoreInterface
{
    public function create(BatchState $state): void;

    public function find(string $id): ?BatchState;

    public function recordSuccess(string $id): ?BatchState;

    public function recordFailure(string $id): ?BatchState;

    public function cancel(string $id): void;

    public function markFinished(string $id, int $timestamp): void;
}
