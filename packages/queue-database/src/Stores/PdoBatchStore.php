<?php
declare(strict_types=1);

namespace NeoFramework\QueueDatabase\Stores;

use NeoFramework\QueueDatabase\BatchState;
use NeoFramework\QueueDatabase\BatchStoreInterface;
use NeoFramework\QueueDatabase\Support\PdoHelper;
use PDO;
use PDOStatement;

/**
 * Store transacional de batches via PDO compatível com PostgreSQL, MySQL/MariaDB e SQLite.
 */
final readonly class PdoBatchStore implements BatchStoreInterface
{
    private string $driver;
    private string $table;

    public function __construct(
        private PDO $pdo,
        string $table = 'neo_job_batches',
    ) {
        PdoHelper::assertValidIdentifier($table, 'batch store table');
        $this->driver = PdoHelper::detectDriver($this->pdo, 'PdoBatchStore');
        $this->table = $table;
    }

    public function ensureSchema(): void
    {
        foreach (self::schemaStatements($this->driver, $this->table) as $sql) {
            $this->pdo->exec($sql);
        }
    }

    /**
     * @return list<string>
     */
    public static function schemaStatements(string $driver = 'pgsql', string $table = 'neo_job_batches'): array
    {
        PdoHelper::assertValidIdentifier($table, 'batch store table');
        $driver = PdoHelper::assertSupportedDriver($driver, 'PdoBatchStore');

        $quotedTable = PdoHelper::quoteIdentifier($driver, $table);
        $createdIndex = "{$table}_created_idx";

        if ($driver === 'mysql') {
            return [
                "CREATE TABLE IF NOT EXISTS {$quotedTable} ("
                . 'id VARCHAR(191) NOT NULL PRIMARY KEY, '
                . 'name VARCHAR(191) NOT NULL, '
                . 'total_jobs INT NOT NULL, '
                . 'pending_jobs INT NOT NULL, '
                . 'failed_jobs INT NOT NULL DEFAULT 0, '
                . 'cancelled TINYINT(1) NOT NULL DEFAULT 0, '
                . 'allow_failures TINYINT(1) NOT NULL DEFAULT 0, '
                . 'created_at BIGINT NOT NULL, '
                . 'finished_at BIGINT NULL, '
                . "INDEX `{$createdIndex}` (created_at)"
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ];
        }

        if ($driver === 'pgsql') {
            return [
                "CREATE TABLE IF NOT EXISTS {$quotedTable} ("
                . 'id VARCHAR(191) NOT NULL PRIMARY KEY, '
                . 'name VARCHAR(191) NOT NULL, '
                . 'total_jobs INTEGER NOT NULL, '
                . 'pending_jobs INTEGER NOT NULL, '
                . 'failed_jobs INTEGER NOT NULL DEFAULT 0, '
                . 'cancelled BOOLEAN NOT NULL DEFAULT FALSE, '
                . 'allow_failures BOOLEAN NOT NULL DEFAULT FALSE, '
                . 'created_at BIGINT NOT NULL, '
                . 'finished_at BIGINT NULL'
                . ')',
                "CREATE INDEX IF NOT EXISTS \"{$createdIndex}\" ON {$quotedTable} (created_at)",
            ];
        }

        return [
            "CREATE TABLE IF NOT EXISTS {$quotedTable} ("
            . 'id TEXT NOT NULL PRIMARY KEY, '
            . 'name TEXT NOT NULL, '
            . 'total_jobs INTEGER NOT NULL, '
            . 'pending_jobs INTEGER NOT NULL, '
            . 'failed_jobs INTEGER NOT NULL DEFAULT 0, '
            . 'cancelled INTEGER NOT NULL DEFAULT 0, '
            . 'allow_failures INTEGER NOT NULL DEFAULT 0, '
            . 'created_at INTEGER NOT NULL, '
            . 'finished_at INTEGER NULL'
            . ')',
            "CREATE INDEX IF NOT EXISTS \"{$createdIndex}\" ON {$quotedTable} (created_at)",
        ];
    }

    public function create(BatchState $state): void
    {
        $table = $this->quoteTable();
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$table} (id, name, total_jobs, pending_jobs, failed_jobs, cancelled, allow_failures, created_at, finished_at) "
            . 'VALUES (:id, :name, :total_jobs, :pending_jobs, :failed_jobs, :cancelled, :allow_failures, :created_at, :finished_at)'
        );

        $stmt->bindValue(':id', $state->id, PDO::PARAM_STR);
        $stmt->bindValue(':name', $state->name, PDO::PARAM_STR);
        $stmt->bindValue(':total_jobs', $state->totalJobs, PDO::PARAM_INT);
        $stmt->bindValue(':pending_jobs', $state->pendingJobs, PDO::PARAM_INT);
        $stmt->bindValue(':failed_jobs', $state->failedJobs, PDO::PARAM_INT);
        $this->bindBool($stmt, ':cancelled', $state->cancelled);
        $this->bindBool($stmt, ':allow_failures', $state->allowFailures);
        $stmt->bindValue(':created_at', $state->createdAt, PDO::PARAM_INT);
        $stmt->bindValue(':finished_at', $state->finishedAt, $state->finishedAt === null ? PDO::PARAM_NULL : PDO::PARAM_INT);

        $stmt->execute();
    }

    public function find(string $id): ?BatchState
    {
        if ($id === '') {
            return null;
        }

        $table = $this->quoteTable();
        $stmt = $this->pdo->prepare(
            'SELECT id, name, total_jobs, pending_jobs, failed_jobs, cancelled, allow_failures, created_at, finished_at '
            . "FROM {$table} WHERE id = :id LIMIT 1"
        );
        $stmt->bindValue(':id', $id, PDO::PARAM_STR);
        $stmt->execute();

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return $this->hydrateRow($row);
    }

    public function recordSuccess(string $id): ?BatchState
    {
        if ($id === '') {
            return null;
        }

        return PdoHelper::withTransaction($this->pdo, $this->driver, function () use ($id): ?BatchState {
            $table = $this->quoteTable();
            $update = $this->pdo->prepare(
                "UPDATE {$table} "
                . 'SET pending_jobs = CASE WHEN pending_jobs > 0 THEN pending_jobs - 1 ELSE 0 END '
                . 'WHERE id = :id'
            );
            $update->bindValue(':id', $id, PDO::PARAM_STR);
            $update->execute();

            return $this->find($id);
        });
    }

    public function recordFailure(string $id): ?BatchState
    {
        if ($id === '') {
            return null;
        }

        return PdoHelper::withTransaction($this->pdo, $this->driver, function () use ($id): ?BatchState {
            $table = $this->quoteTable();
            $update = $this->pdo->prepare(
                "UPDATE {$table} "
                . 'SET pending_jobs = CASE WHEN pending_jobs > 0 THEN pending_jobs - 1 ELSE 0 END, '
                . 'failed_jobs = failed_jobs + 1 '
                . 'WHERE id = :id'
            );
            $update->bindValue(':id', $id, PDO::PARAM_STR);
            $update->execute();

            return $this->find($id);
        });
    }

    public function cancel(string $id): void
    {
        if ($id === '') {
            return;
        }

        $table = $this->quoteTable();
        $stmt = $this->pdo->prepare("UPDATE {$table} SET cancelled = :cancelled WHERE id = :id");
        $this->bindBool($stmt, ':cancelled', true);
        $stmt->bindValue(':id', $id, PDO::PARAM_STR);
        $stmt->execute();
    }

    public function markFinished(string $id, int $timestamp): void
    {
        if ($id === '') {
            return;
        }

        $table = $this->quoteTable();
        $stmt = $this->pdo->prepare(
            "UPDATE {$table} SET finished_at = :finished_at WHERE id = :id AND finished_at IS NULL"
        );
        $stmt->bindValue(':finished_at', $timestamp, PDO::PARAM_INT);
        $stmt->bindValue(':id', $id, PDO::PARAM_STR);
        $stmt->execute();
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateRow(array $row): BatchState
    {
        return new BatchState(
            id: (string) ($row['id'] ?? ''),
            name: (string) ($row['name'] ?? ''),
            totalJobs: (int) ($row['total_jobs'] ?? 0),
            pendingJobs: (int) ($row['pending_jobs'] ?? 0),
            failedJobs: (int) ($row['failed_jobs'] ?? 0),
            cancelled: filter_var($row['cancelled'] ?? false, FILTER_VALIDATE_BOOL),
            allowFailures: filter_var($row['allow_failures'] ?? false, FILTER_VALIDATE_BOOL),
            createdAt: (int) ($row['created_at'] ?? 0),
            finishedAt: isset($row['finished_at']) ? (int) $row['finished_at'] : null,
        );
    }

    private function bindBool(PDOStatement $stmt, string $param, bool $value): void
    {
        if ($this->driver === 'pgsql') {
            $stmt->bindValue($param, $value, PDO::PARAM_BOOL);

            return;
        }

        $stmt->bindValue($param, $value ? 1 : 0, PDO::PARAM_INT);
    }

    private function quoteTable(): string
    {
        return PdoHelper::quoteIdentifier($this->driver, $this->table);
    }
}
