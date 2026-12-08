<?php
declare(strict_types=1);

namespace NeoFramework\QueueDatabase;

use NeoFramework\Core\Jobs\Entity\JobEntity;

/**
 * Registro imutável de um job movido para a dead-letter queue (DLQ).
 */
final readonly class FailedJobRecord
{
    public function __construct(
        public string $id,
        public string $queue,
        public string $payload,
        public string $error,
        public int $failedAt,
    ) {
    }

    public function toJobEntity(): JobEntity
    {
        return JobEntity::fromJson($this->payload);
    }
}
