<?php
declare(strict_types=1);

namespace NeoFramework\QueueDatabase;

use InvalidArgumentException;
use NeoFramework\Core\Jobs\Entity\JobEntity;
use NeoFramework\Core\Jobs\Interfaces\Client;
use NeoFramework\Core\RateLimit\ClockInterface;
use NeoFramework\Core\RateLimit\SystemClock;
use NeoFramework\QueueDatabase\Support\PdoHelper;
use PDO;

/**
 * Driver de fila em banco relacional via PDO compatível com PostgreSQL, MySQL/MariaDB e SQLite.
 */
final readonly class DatabaseQueueClient implements Client
{
    private BackoffStrategy $backoff;
    private ClockInterface $clock;
    private string $driver;
    private string $jobsTable;
    private string $failedTable;
    private string $locksTable;

    public function __construct(
        private PDO $pdo,
        ?BackoffStrategy $backoff = null,
        ?ClockInterface $clock = null,
        string $jobsTable = 'neo_jobs',
        string $failedTable = 'neo_failed_jobs',
        string $locksTable = 'neo_job_locks',
    ) {
        PdoHelper::assertValidIdentifier($jobsTable, 'jobs table');
        PdoHelper::assertValidIdentifier($failedTable, 'failed jobs table');
        PdoHelper::assertValidIdentifier($locksTable, 'locks table');

        $this->driver = PdoHelper::detectDriver($this->pdo, 'DatabaseQueueClient');
        $this->backoff = $backoff ?? BackoffStrategy::fixed(0);
        $this->clock = $clock ?? new SystemClock();
        $this->jobsTable = $jobsTable;
        $this->failedTable = $failedTable;
        $this->locksTable = $locksTable;
    }

    public function ensureSchema(): void
    {
        foreach (self::schemaStatements($this->driver, $this->jobsTable, $this->failedTable, $this->locksTable) as $sql) {
            $this->pdo->exec($sql);
        }
    }

    /**
     * @return list<string>
     */
    public static function schemaStatements(
        string $driver = 'pgsql',
        string $jobsTable = 'neo_jobs',
        string $failedTable = 'neo_failed_jobs',
        string $locksTable = 'neo_job_locks',
    ): array {
        PdoHelper::assertValidIdentifier($jobsTable, 'jobs table');
        PdoHelper::assertValidIdentifier($failedTable, 'failed jobs table');
        PdoHelper::assertValidIdentifier($locksTable, 'locks table');
        $driver = PdoHelper::assertSupportedDriver($driver, 'DatabaseQueueClient');

        $quotedJobs = PdoHelper::quoteIdentifier($driver, $jobsTable);
        $quotedFailed = PdoHelper::quoteIdentifier($driver, $failedTable);
        $quotedLocks = PdoHelper::quoteIdentifier($driver, $locksTable);

        $jobsIdUq = "{$jobsTable}_id_uq";
        $jobsReadyIdx = "{$jobsTable}_queue_ready_idx";
        $failedIdUq = "{$failedTable}_id_uq";
        $failedQueueIdx = "{$failedTable}_queue_failed_idx";
        $locksExpiresIdx = "{$locksTable}_expires_idx";

        if ($driver === 'mysql') {
            return [
                "CREATE TABLE IF NOT EXISTS {$quotedJobs} ("
                . 'seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, '
                . 'id VARCHAR(191) NOT NULL, '
                . 'queue VARCHAR(191) NOT NULL, '
                . 'payload LONGTEXT NOT NULL, '
                . 'status VARCHAR(32) NOT NULL, '
                . 'attempts INT NOT NULL DEFAULT 0, '
                . 'available_at BIGINT NOT NULL, '
                . 'reserved_at BIGINT NULL, '
                . 'completed_at BIGINT NULL, '
                . 'result LONGTEXT NULL, '
                . 'error TEXT NULL, '
                . 'created_at BIGINT NOT NULL, '
                . 'updated_at BIGINT NOT NULL, '
                . "UNIQUE INDEX `{$jobsIdUq}` (id), "
                . "INDEX `{$jobsReadyIdx}` (queue, status, available_at, reserved_at, seq)"
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
                "CREATE TABLE IF NOT EXISTS {$quotedFailed} ("
                . 'seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, '
                . 'id VARCHAR(191) NOT NULL, '
                . 'queue VARCHAR(191) NOT NULL, '
                . 'payload LONGTEXT NOT NULL, '
                . 'error TEXT NOT NULL, '
                . 'failed_at BIGINT NOT NULL, '
                . "UNIQUE INDEX `{$failedIdUq}` (id), "
                . "INDEX `{$failedQueueIdx}` (queue, failed_at, seq)"
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
                "CREATE TABLE IF NOT EXISTS {$quotedLocks} ("
                . 'job_id VARCHAR(191) NOT NULL PRIMARY KEY, '
                . 'expires_at BIGINT NOT NULL, '
                . "INDEX `{$locksExpiresIdx}` (expires_at)"
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ];
        }

        if ($driver === 'pgsql') {
            return [
                "CREATE TABLE IF NOT EXISTS {$quotedJobs} ("
                . 'seq BIGSERIAL PRIMARY KEY, '
                . 'id VARCHAR(191) NOT NULL, '
                . 'queue VARCHAR(191) NOT NULL, '
                . 'payload TEXT NOT NULL, '
                . 'status VARCHAR(32) NOT NULL, '
                . 'attempts INTEGER NOT NULL DEFAULT 0, '
                . 'available_at BIGINT NOT NULL, '
                . 'reserved_at BIGINT NULL, '
                . 'completed_at BIGINT NULL, '
                . 'result TEXT NULL, '
                . 'error TEXT NULL, '
                . 'created_at BIGINT NOT NULL, '
                . 'updated_at BIGINT NOT NULL'
                . ')',
                "CREATE UNIQUE INDEX IF NOT EXISTS \"{$jobsIdUq}\" ON {$quotedJobs} (id)",
                "CREATE INDEX IF NOT EXISTS \"{$jobsReadyIdx}\" ON {$quotedJobs} (queue, status, available_at, reserved_at, seq)",
                "CREATE TABLE IF NOT EXISTS {$quotedFailed} ("
                . 'seq BIGSERIAL PRIMARY KEY, '
                . 'id VARCHAR(191) NOT NULL, '
                . 'queue VARCHAR(191) NOT NULL, '
                . 'payload TEXT NOT NULL, '
                . 'error TEXT NOT NULL, '
                . 'failed_at BIGINT NOT NULL'
                . ')',
                "CREATE UNIQUE INDEX IF NOT EXISTS \"{$failedIdUq}\" ON {$quotedFailed} (id)",
                "CREATE INDEX IF NOT EXISTS \"{$failedQueueIdx}\" ON {$quotedFailed} (queue, failed_at, seq)",
                "CREATE TABLE IF NOT EXISTS {$quotedLocks} ("
                . 'job_id VARCHAR(191) NOT NULL PRIMARY KEY, '
                . 'expires_at BIGINT NOT NULL'
                . ')',
                "CREATE INDEX IF NOT EXISTS \"{$locksExpiresIdx}\" ON {$quotedLocks} (expires_at)",
            ];
        }

        return [
            "CREATE TABLE IF NOT EXISTS {$quotedJobs} ("
            . 'seq INTEGER PRIMARY KEY AUTOINCREMENT, '
            . 'id TEXT NOT NULL, '
            . 'queue TEXT NOT NULL, '
            . 'payload TEXT NOT NULL, '
            . 'status TEXT NOT NULL, '
            . 'attempts INTEGER NOT NULL DEFAULT 0, '
            . 'available_at INTEGER NOT NULL, '
            . 'reserved_at INTEGER NULL, '
            . 'completed_at INTEGER NULL, '
            . 'result TEXT NULL, '
            . 'error TEXT NULL, '
            . 'created_at INTEGER NOT NULL, '
            . 'updated_at INTEGER NOT NULL'
            . ')',
            "CREATE UNIQUE INDEX IF NOT EXISTS \"{$jobsIdUq}\" ON {$quotedJobs} (id)",
            "CREATE INDEX IF NOT EXISTS \"{$jobsReadyIdx}\" ON {$quotedJobs} (queue, status, available_at, reserved_at, seq)",
            "CREATE TABLE IF NOT EXISTS {$quotedFailed} ("
            . 'seq INTEGER PRIMARY KEY AUTOINCREMENT, '
            . 'id TEXT NOT NULL, '
            . 'queue TEXT NOT NULL, '
            . 'payload TEXT NOT NULL, '
            . 'error TEXT NOT NULL, '
            . 'failed_at INTEGER NOT NULL'
            . ')',
            "CREATE UNIQUE INDEX IF NOT EXISTS \"{$failedIdUq}\" ON {$quotedFailed} (id)",
            "CREATE INDEX IF NOT EXISTS \"{$failedQueueIdx}\" ON {$quotedFailed} (queue, failed_at, seq)",
            "CREATE TABLE IF NOT EXISTS {$quotedLocks} ("
            . 'job_id TEXT NOT NULL PRIMARY KEY, '
            . 'expires_at INTEGER NOT NULL'
            . ')',
            "CREATE INDEX IF NOT EXISTS \"{$locksExpiresIdx}\" ON {$quotedLocks} (expires_at)",
        ];
    }

    public function enqueue(JobEntity $job, string $queue = 'default'): bool
    {
        $now = $this->clock->now();
        $schedule = $job->getSchedule();

        if ($schedule !== null && $schedule->getTimestamp() > $now) {
            return $this->scheduleJob($job, $queue);
        }

        $availableAt = $schedule !== null ? $schedule->getTimestamp() : $now;

        PdoHelper::withTransaction($this->pdo, $this->driver, function () use ($job, $queue, $availableAt, $now): void {
            $this->reinsertJobRow($job, $queue, 'pending', $availableAt, null, null, $now);
        });

        return true;
    }

    public function dequeue(string $queue = 'default'): ?JobEntity
    {
        return PdoHelper::withTransaction($this->pdo, $this->driver, function () use ($queue): ?JobEntity {
            $now = $this->clock->now();
            $table = $this->quoteTable($this->jobsTable);
            $forUpdate = $this->driver === 'sqlite' ? '' : ' FOR UPDATE SKIP LOCKED';

            $stmt = $this->pdo->prepare(
                'SELECT seq, id, payload, attempts, result, error '
                . "FROM {$table} "
                . "WHERE queue = :queue AND status IN ('pending', 'scheduled') "
                . 'AND available_at <= :now AND reserved_at IS NULL '
                . 'ORDER BY available_at ASC, seq ASC '
                . 'LIMIT 1' . $forUpdate
            );
            $stmt->bindValue(':queue', $queue, PDO::PARAM_STR);
            $stmt->bindValue(':now', $now, PDO::PARAM_INT);
            $stmt->execute();

            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                return null;
            }

            $job = $this->hydrateJob($row, 'processing');
            $update = $this->pdo->prepare(
                "UPDATE {$table} "
                . "SET status = 'processing', reserved_at = :reserved_at, updated_at = :updated_at, payload = :payload "
                . 'WHERE seq = :seq'
            );
            $update->bindValue(':reserved_at', $now, PDO::PARAM_INT);
            $update->bindValue(':updated_at', $now, PDO::PARAM_INT);
            $update->bindValue(':payload', $job->toJson(), PDO::PARAM_STR);
            $update->bindValue(':seq', (int) $row['seq'], PDO::PARAM_INT);
            $update->execute();

            return $job;
        });
    }

    public function size(string $queue = 'default'): int
    {
        $table = $this->quoteTable($this->jobsTable);
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM {$table} "
            . "WHERE queue = :queue AND status = 'pending' AND available_at <= :now AND reserved_at IS NULL"
        );
        $stmt->bindValue(':queue', $queue, PDO::PARAM_STR);
        $stmt->bindValue(':now', $this->clock->now(), PDO::PARAM_INT);
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    public function clear(string $queue = 'default'): int
    {
        $table = $this->quoteTable($this->jobsTable);
        $stmt = $this->pdo->prepare(
            "DELETE FROM {$table} WHERE queue = :queue AND status IN ('pending', 'scheduled')"
        );
        $stmt->bindValue(':queue', $queue, PDO::PARAM_STR);
        $stmt->execute();

        return $stmt->rowCount();
    }

    /**
     * @return list<JobEntity>
     */
    public function getJobs(string $queue = 'default', int $limit = 10): array
    {
        if ($limit < 1) {
            return [];
        }

        $table = $this->quoteTable($this->jobsTable);
        $stmt = $this->pdo->prepare(
            'SELECT id, payload, attempts, status, result, error '
            . "FROM {$table} "
            . "WHERE queue = :queue AND status = 'pending' AND available_at <= :now AND reserved_at IS NULL "
            . 'ORDER BY available_at ASC, seq ASC '
            . 'LIMIT :limit'
        );
        $stmt->bindValue(':queue', $queue, PDO::PARAM_STR);
        $stmt->bindValue(':now', $this->clock->now(), PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $this->hydrateJobList($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function lock(string $jobId, int $ttl = 60): bool
    {
        if ($jobId === '') {
            throw new InvalidArgumentException('Job lock id cannot be empty.');
        }

        if ($ttl < 1) {
            throw new InvalidArgumentException('Job lock TTL must be at least 1 second.');
        }

        return PdoHelper::withTransaction($this->pdo, $this->driver, function () use ($jobId, $ttl): bool {
            $now = $this->clock->now();
            $expiresAt = $now + $ttl;
            $table = $this->quoteTable($this->locksTable);

            if ($this->driver === 'sqlite') {
                $stmt = $this->pdo->prepare("SELECT expires_at FROM {$table} WHERE job_id = :job_id");
                $stmt->bindValue(':job_id', $jobId, PDO::PARAM_STR);
                $stmt->execute();
                $existing = $stmt->fetchColumn();

                if ($existing !== false) {
                    if ((int) $existing > $now) {
                        return false;
                    }

                    $update = $this->pdo->prepare(
                        "UPDATE {$table} SET expires_at = :expires_at WHERE job_id = :job_id"
                    );
                    $update->bindValue(':expires_at', $expiresAt, PDO::PARAM_INT);
                    $update->bindValue(':job_id', $jobId, PDO::PARAM_STR);
                    $update->execute();

                    return true;
                }

                $insert = $this->pdo->prepare(
                    "INSERT INTO {$table} (job_id, expires_at) VALUES (:job_id, :expires_at)"
                );
                $insert->bindValue(':job_id', $jobId, PDO::PARAM_STR);
                $insert->bindValue(':expires_at', $expiresAt, PDO::PARAM_INT);
                $insert->execute();

                return true;
            }

            $purge = $this->pdo->prepare(
                "DELETE FROM {$table} WHERE job_id = :job_id AND expires_at <= :now"
            );
            $purge->bindValue(':job_id', $jobId, PDO::PARAM_STR);
            $purge->bindValue(':now', $now, PDO::PARAM_INT);
            $purge->execute();

            $sql = $this->driver === 'mysql'
                ? "INSERT IGNORE INTO {$table} (job_id, expires_at) VALUES (:job_id, :expires_at)"
                : "INSERT INTO {$table} (job_id, expires_at) VALUES (:job_id, :expires_at) ON CONFLICT (job_id) DO NOTHING";

            $insert = $this->pdo->prepare($sql);
            $insert->bindValue(':job_id', $jobId, PDO::PARAM_STR);
            $insert->bindValue(':expires_at', $expiresAt, PDO::PARAM_INT);
            $insert->execute();

            return $insert->rowCount() > 0;
        });
    }

    public function unlock(string $jobId): bool
    {
        if ($jobId === '') {
            return false;
        }

        $table = $this->quoteTable($this->locksTable);
        $stmt = $this->pdo->prepare("DELETE FROM {$table} WHERE job_id = :job_id");
        $stmt->bindValue(':job_id', $jobId, PDO::PARAM_STR);
        $stmt->execute();

        return $stmt->rowCount() > 0;
    }

    public function retry(JobEntity $job, string $queue = 'default', int $attempts = 0): bool
    {
        if ($attempts > 0) {
            $job->setAttempts($attempts);
        } else {
            $job->incrementAttempts();
        }

        $now = $this->clock->now();
        $delay = $this->backoff->delayForAttempt($job->getAttempts());
        $availableAt = $now + $delay;
        $status = $delay > 0 ? 'scheduled' : 'pending';

        PdoHelper::withTransaction($this->pdo, $this->driver, function () use ($job, $queue, $status, $availableAt, $now): void {
            $this->reinsertJobRow($job, $queue, $status, $availableAt, null, null, $now);
        });

        return true;
    }

    public function scheduleJob(JobEntity $job, string $queue = 'default'): bool
    {
        $now = $this->clock->now();
        $schedule = $job->getSchedule();
        $availableAt = $schedule !== null ? $schedule->getTimestamp() : $now;

        PdoHelper::withTransaction($this->pdo, $this->driver, function () use ($job, $queue, $availableAt, $now): void {
            $this->reinsertJobRow($job, $queue, 'scheduled', $availableAt, null, null, $now);
        });

        return true;
    }

    /**
     * @return list<JobEntity>
     */
    public function getDueJobs(string $queue = 'default'): array
    {
        $table = $this->quoteTable($this->jobsTable);
        $stmt = $this->pdo->prepare(
            'SELECT id, payload, attempts, status, result, error '
            . "FROM {$table} "
            . "WHERE queue = :queue AND status = 'scheduled' AND available_at <= :now AND reserved_at IS NULL "
            . 'ORDER BY available_at ASC, seq ASC'
        );
        $stmt->bindValue(':queue', $queue, PDO::PARAM_STR);
        $stmt->bindValue(':now', $this->clock->now(), PDO::PARAM_INT);
        $stmt->execute();

        return $this->hydrateJobList($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function migrateScheduledJobs(string $queue = 'default'): int
    {
        $table = $this->quoteTable($this->jobsTable);
        $stmt = $this->pdo->prepare(
            "UPDATE {$table} "
            . "SET status = 'pending', updated_at = :updated_at "
            . "WHERE queue = :queue AND status = 'scheduled' AND available_at <= :now AND reserved_at IS NULL"
        );
        $now = $this->clock->now();
        $stmt->bindValue(':updated_at', $now, PDO::PARAM_INT);
        $stmt->bindValue(':queue', $queue, PDO::PARAM_STR);
        $stmt->bindValue(':now', $now, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->rowCount();
    }

    public function markAsCompleted(JobEntity $job, ?string $result = null): bool
    {
        if ($result !== null) {
            $job->setResult($result);
        }
        $job->setStatus('completed');

        PdoHelper::withTransaction($this->pdo, $this->driver, function () use ($job): void {
            $now = $this->clock->now();
            $jobsTable = $this->quoteTable($this->jobsTable);

            if ($this->hasJobRow($job->getId())) {
                $stmt = $this->pdo->prepare(
                    "UPDATE {$jobsTable} "
                    . "SET status = 'completed', result = :result, completed_at = :completed_at, "
                    . 'reserved_at = NULL, updated_at = :updated_at, payload = :payload '
                    . 'WHERE id = :id'
                );
                $stmt->bindValue(':result', $job->getResult(), $job->getResult() === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
                $stmt->bindValue(':completed_at', $now, PDO::PARAM_INT);
                $stmt->bindValue(':updated_at', $now, PDO::PARAM_INT);
                $stmt->bindValue(':payload', $job->toJson(), PDO::PARAM_STR);
                $stmt->bindValue(':id', $job->getId(), PDO::PARAM_STR);
                $stmt->execute();
            } else {
                $this->reinsertJobRow($job, 'default', 'completed', $now, null, $now, $now);
            }

            $this->deleteLockRow($job->getId());
        });

        return true;
    }

    public function markAsFailed(JobEntity $job, string $error, string $queue = 'default'): bool
    {
        $job->setStatus('failed');
        $job->setError($error);
        $payload = $job->toJson();

        PdoHelper::withTransaction($this->pdo, $this->driver, function () use ($job, $error, $queue, $payload): void {
            $now = $this->clock->now();
            $this->reinsertJobRow($job, $queue, 'failed', $now, null, null, $now);

            $failedTable = $this->quoteTable($this->failedTable);
            $deleteFailed = $this->pdo->prepare("DELETE FROM {$failedTable} WHERE id = :id");
            $deleteFailed->bindValue(':id', $job->getId(), PDO::PARAM_STR);
            $deleteFailed->execute();

            $insertFailed = $this->pdo->prepare(
                "INSERT INTO {$failedTable} (id, queue, payload, error, failed_at) "
                . 'VALUES (:id, :queue, :payload, :error, :failed_at)'
            );
            $insertFailed->bindValue(':id', $job->getId(), PDO::PARAM_STR);
            $insertFailed->bindValue(':queue', $queue, PDO::PARAM_STR);
            $insertFailed->bindValue(':payload', $payload, PDO::PARAM_STR);
            $insertFailed->bindValue(':error', $error, PDO::PARAM_STR);
            $insertFailed->bindValue(':failed_at', $now, PDO::PARAM_INT);
            $insertFailed->execute();

            $this->deleteLockRow($job->getId());
        });

        return true;
    }

    /**
     * Lista registros na dead-letter queue (DLQ) ordenados da falha mais recente para a mais antiga.
     *
     * @return list<FailedJobRecord>
     */
    public function failedJobs(?string $queue = null, int $limit = 50): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Limit must be at least 1.');
        }

        $table = $this->quoteTable($this->failedTable);
        $where = $queue !== null ? 'WHERE queue = :queue ' : '';
        $stmt = $this->pdo->prepare(
            "SELECT id, queue, payload, error, failed_at FROM {$table} "
            . $where
            . 'ORDER BY failed_at DESC, seq DESC '
            . 'LIMIT :limit'
        );

        if ($queue !== null) {
            $stmt->bindValue(':queue', $queue, PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        $records = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }

            $records[] = new FailedJobRecord(
                id: (string) ($row['id'] ?? ''),
                queue: (string) ($row['queue'] ?? 'default'),
                payload: (string) ($row['payload'] ?? ''),
                error: (string) ($row['error'] ?? ''),
                failedAt: (int) ($row['failed_at'] ?? 0),
            );
        }

        return $records;
    }

    /**
     * Reenfileira um job da DLQ zerando tentativas e mensagem de erro.
     */
    public function retryFailed(string $jobId): bool
    {
        if ($jobId === '') {
            return false;
        }

        return PdoHelper::withTransaction($this->pdo, $this->driver, function () use ($jobId): bool {
            $failedTable = $this->quoteTable($this->failedTable);
            $forUpdate = $this->driver === 'sqlite' ? '' : ' FOR UPDATE';
            $stmt = $this->pdo->prepare(
                "SELECT id, queue, payload FROM {$failedTable} WHERE id = :id LIMIT 1" . $forUpdate
            );
            $stmt->bindValue(':id', $jobId, PDO::PARAM_STR);
            $stmt->execute();

            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                return false;
            }

            $job = JobEntity::fromJson((string) ($row['payload'] ?? ''));
            $job->setId((string) ($row['id'] ?? $job->getId()));
            $job->setAttempts(0);
            $job->setResult(null);
            $job->setError(null);

            $now = $this->clock->now();
            $queue = (string) ($row['queue'] ?? 'default');
            $this->reinsertJobRow($job, $queue, 'pending', $now, null, null, $now);

            $delete = $this->pdo->prepare("DELETE FROM {$failedTable} WHERE id = :id");
            $delete->bindValue(':id', $jobId, PDO::PARAM_STR);
            $delete->execute();

            return true;
        });
    }

    /**
     * Remove registros da dead-letter queue (de uma fila específica ou de todas).
     */
    public function flushFailed(?string $queue = null): int
    {
        $table = $this->quoteTable($this->failedTable);
        if ($queue !== null) {
            $stmt = $this->pdo->prepare("DELETE FROM {$table} WHERE queue = :queue");
            $stmt->bindValue(':queue', $queue, PDO::PARAM_STR);
            $stmt->execute();

            return $stmt->rowCount();
        }

        $stmt = $this->pdo->prepare("DELETE FROM {$table}");
        $stmt->execute();

        return $stmt->rowCount();
    }

    private function reinsertJobRow(
        JobEntity $job,
        string $queue,
        string $status,
        int $availableAt,
        ?int $reservedAt,
        ?int $completedAt,
        int $now,
    ): void {
        $job->setStatus($status);
        $table = $this->quoteTable($this->jobsTable);

        $createdAt = $this->findJobCreatedAt($job->getId()) ?? $now;

        $delete = $this->pdo->prepare("DELETE FROM {$table} WHERE id = :id");
        $delete->bindValue(':id', $job->getId(), PDO::PARAM_STR);
        $delete->execute();

        $insert = $this->pdo->prepare(
            "INSERT INTO {$table} (id, queue, payload, status, attempts, available_at, reserved_at, completed_at, result, error, created_at, updated_at) "
            . 'VALUES (:id, :queue, :payload, :status, :attempts, :available_at, :reserved_at, :completed_at, :result, :error, :created_at, :updated_at)'
        );
        $insert->bindValue(':id', $job->getId(), PDO::PARAM_STR);
        $insert->bindValue(':queue', $queue, PDO::PARAM_STR);
        $insert->bindValue(':payload', $job->toJson(), PDO::PARAM_STR);
        $insert->bindValue(':status', $status, PDO::PARAM_STR);
        $insert->bindValue(':attempts', $job->getAttempts(), PDO::PARAM_INT);
        $insert->bindValue(':available_at', $availableAt, PDO::PARAM_INT);
        $insert->bindValue(':reserved_at', $reservedAt, $reservedAt === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $insert->bindValue(':completed_at', $completedAt, $completedAt === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $insert->bindValue(':result', $job->getResult(), $job->getResult() === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $insert->bindValue(':error', $job->getError(), $job->getError() === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $insert->bindValue(':created_at', $createdAt, PDO::PARAM_INT);
        $insert->bindValue(':updated_at', $now, PDO::PARAM_INT);
        $insert->execute();
    }

    private function findJobCreatedAt(string $jobId): ?int
    {
        $table = $this->quoteTable($this->jobsTable);
        $stmt = $this->pdo->prepare("SELECT created_at FROM {$table} WHERE id = :id LIMIT 1");
        $stmt->bindValue(':id', $jobId, PDO::PARAM_STR);
        $stmt->execute();

        $value = $stmt->fetchColumn();

        return $value !== false ? (int) $value : null;
    }

    private function hasJobRow(string $jobId): bool
    {
        $table = $this->quoteTable($this->jobsTable);
        $stmt = $this->pdo->prepare("SELECT 1 FROM {$table} WHERE id = :id LIMIT 1");
        $stmt->bindValue(':id', $jobId, PDO::PARAM_STR);
        $stmt->execute();

        return $stmt->fetchColumn() !== false;
    }

    private function deleteLockRow(string $jobId): void
    {
        $locksTable = $this->quoteTable($this->locksTable);
        $stmt = $this->pdo->prepare("DELETE FROM {$locksTable} WHERE job_id = :job_id");
        $stmt->bindValue(':job_id', $jobId, PDO::PARAM_STR);
        $stmt->execute();
    }

    /**
     * @param list<mixed> $rows
     * @return list<JobEntity>
     */
    private function hydrateJobList(array $rows): array
    {
        $jobs = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $jobs[] = $this->hydrateJob($row);
        }

        return $jobs;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateJob(array $row, ?string $overrideStatus = null): JobEntity
    {
        $job = JobEntity::fromJson((string) ($row['payload'] ?? ''));
        if (isset($row['id'])) {
            $job->setId((string) $row['id']);
        }
        if (isset($row['attempts'])) {
            $job->setAttempts((int) $row['attempts']);
        }
        if ($overrideStatus !== null) {
            $job->setStatus($overrideStatus);
        } elseif (isset($row['status'])) {
            $job->setStatus((string) $row['status']);
        }
        if (array_key_exists('result', $row)) {
            $job->setResult(isset($row['result']) ? (string) $row['result'] : null);
        }
        if (array_key_exists('error', $row)) {
            $job->setError(isset($row['error']) ? (string) $row['error'] : null);
        }

        return $job;
    }

    private function quoteTable(string $table): string
    {
        return PdoHelper::quoteIdentifier($this->driver, $table);
    }
}
