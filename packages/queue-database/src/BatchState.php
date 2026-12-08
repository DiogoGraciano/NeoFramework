<?php
declare(strict_types=1);

namespace NeoFramework\QueueDatabase;

/**
 * Snapshot imutável do estado atual de um lote de jobs.
 */
final readonly class BatchState
{
    public function __construct(
        public string $id,
        public string $name,
        public int $totalJobs,
        public int $pendingJobs,
        public int $failedJobs,
        public bool $cancelled,
        public bool $allowFailures,
        public int $createdAt,
        public ?int $finishedAt = null,
    ) {
    }

    public function progress(): float
    {
        if ($this->totalJobs <= 0) {
            return 100.0;
        }

        $processed = max(0, $this->totalJobs - $this->pendingJobs);

        return min(100.0, ($processed / $this->totalJobs) * 100.0);
    }

    public function finished(): bool
    {
        return $this->finishedAt !== null;
    }

    public function hasFailures(): bool
    {
        return $this->failedJobs > 0;
    }
}
