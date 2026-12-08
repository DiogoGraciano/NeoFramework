<?php
declare(strict_types=1);

namespace NeoFramework\Inspector\Stores;

use InvalidArgumentException;
use NeoFramework\Inspector\EntryStoreInterface;
use NeoFramework\Inspector\EntryType;
use NeoFramework\Inspector\InspectorEntry;
use PDO;

/**
 * Relational PDO entry store compatible with PostgreSQL, MySQL/MariaDB, and SQLite.
 */
final readonly class PdoEntryStore implements EntryStoreInterface
{
    private string $driver;
    private string $table;

    public function __construct(
        private PDO $pdo,
        string $table = 'neo_inspector_entries',
    ) {
        self::assertTableName($table);

        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $normalizedDriver = is_string($driver) ? strtolower($driver) : '';
        if (!in_array($normalizedDriver, ['pgsql', 'mysql', 'sqlite'], true)) {
            throw new InvalidArgumentException("Unsupported PDO driver for PdoEntryStore: '{$normalizedDriver}'.");
        }

        $this->driver = $normalizedDriver;
        $this->table = $table;
    }

    public function ensureSchema(): void
    {
        foreach (self::schemaStatements($this->driver, $this->table) as $sql) {
            $this->pdo->exec($sql);
        }
    }

    /**
     * Returns portable DDL statements for pgsql, mysql, and sqlite.
     *
     * @return list<string>
     */
    public static function schemaStatements(string $driver = 'pgsql', string $table = 'neo_inspector_entries'): array
    {
        self::assertTableName($table);

        $driver = strtolower($driver);
        if (!in_array($driver, ['pgsql', 'mysql', 'sqlite'], true)) {
            throw new InvalidArgumentException("Unsupported PDO driver for PdoEntryStore: '{$driver}'.");
        }

        $quotedTable = $driver === 'mysql' ? "`{$table}`" : "\"{$table}\"";
        $idIndex = "{$table}_id_uidx";
        $batchIndex = "{$table}_batch_id_idx";
        $typeIndex = "{$table}_type_idx";
        $recordedAtIndex = "{$table}_recorded_at_idx";

        if ($driver === 'mysql') {
            return [
                "CREATE TABLE IF NOT EXISTS {$quotedTable} ("
                . 'seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, '
                . 'id VARCHAR(191) NOT NULL, '
                . 'batch_id VARCHAR(191) NOT NULL, '
                . 'type VARCHAR(64) NOT NULL, '
                . 'summary TEXT NOT NULL, '
                . 'duration_ms DOUBLE NULL, '
                . 'status VARCHAR(64) NULL, '
                . 'payload MEDIUMTEXT NOT NULL, '
                . 'tags TEXT NOT NULL, '
                . 'recorded_at DOUBLE NOT NULL, '
                . "UNIQUE INDEX `{$idIndex}` (id), "
                . "INDEX `{$batchIndex}` (batch_id), "
                . "INDEX `{$typeIndex}` (type), "
                . "INDEX `{$recordedAtIndex}` (recorded_at)"
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ];
        }

        if ($driver === 'pgsql') {
            return [
                "CREATE TABLE IF NOT EXISTS {$quotedTable} ("
                . 'seq BIGSERIAL PRIMARY KEY, '
                . 'id VARCHAR(191) NOT NULL, '
                . 'batch_id VARCHAR(191) NOT NULL, '
                . 'type VARCHAR(64) NOT NULL, '
                . 'summary TEXT NOT NULL, '
                . 'duration_ms DOUBLE PRECISION NULL, '
                . 'status VARCHAR(64) NULL, '
                . 'payload TEXT NOT NULL, '
                . 'tags TEXT NOT NULL, '
                . 'recorded_at DOUBLE PRECISION NOT NULL'
                . ')',
                "CREATE UNIQUE INDEX IF NOT EXISTS \"{$idIndex}\" ON {$quotedTable} (id)",
                "CREATE INDEX IF NOT EXISTS \"{$batchIndex}\" ON {$quotedTable} (batch_id)",
                "CREATE INDEX IF NOT EXISTS \"{$typeIndex}\" ON {$quotedTable} (type)",
                "CREATE INDEX IF NOT EXISTS \"{$recordedAtIndex}\" ON {$quotedTable} (recorded_at)",
            ];
        }

        return [
            "CREATE TABLE IF NOT EXISTS {$quotedTable} ("
            . 'seq INTEGER PRIMARY KEY AUTOINCREMENT, '
            . 'id TEXT NOT NULL, '
            . 'batch_id TEXT NOT NULL, '
            . 'type TEXT NOT NULL, '
            . 'summary TEXT NOT NULL, '
            . 'duration_ms REAL NULL, '
            . 'status TEXT NULL, '
            . 'payload TEXT NOT NULL, '
            . 'tags TEXT NOT NULL, '
            . 'recorded_at REAL NOT NULL'
            . ')',
            "CREATE UNIQUE INDEX IF NOT EXISTS \"{$idIndex}\" ON {$quotedTable} (id)",
            "CREATE INDEX IF NOT EXISTS \"{$batchIndex}\" ON {$quotedTable} (batch_id)",
            "CREATE INDEX IF NOT EXISTS \"{$typeIndex}\" ON {$quotedTable} (type)",
            "CREATE INDEX IF NOT EXISTS \"{$recordedAtIndex}\" ON {$quotedTable} (recorded_at)",
        ];
    }

    public function record(InspectorEntry $entry): void
    {
        $table = $this->quoteTable();
        $sql = match ($this->driver) {
            'mysql' => "INSERT INTO {$table} (id, batch_id, type, summary, duration_ms, status, payload, tags, recorded_at) "
                . 'VALUES (:id, :batch_id, :type, :summary, :duration_ms, :status, :payload, :tags, :recorded_at) '
                . 'ON DUPLICATE KEY UPDATE batch_id = VALUES(batch_id), type = VALUES(type), summary = VALUES(summary), '
                . 'duration_ms = VALUES(duration_ms), status = VALUES(status), payload = VALUES(payload), '
                . 'tags = VALUES(tags), recorded_at = VALUES(recorded_at)',
            default => "INSERT INTO {$table} (id, batch_id, type, summary, duration_ms, status, payload, tags, recorded_at) "
                . 'VALUES (:id, :batch_id, :type, :summary, :duration_ms, :status, :payload, :tags, :recorded_at) '
                . 'ON CONFLICT (id) DO UPDATE SET batch_id = EXCLUDED.batch_id, type = EXCLUDED.type, summary = EXCLUDED.summary, '
                . 'duration_ms = EXCLUDED.duration_ms, status = EXCLUDED.status, payload = EXCLUDED.payload, '
                . 'tags = EXCLUDED.tags, recorded_at = EXCLUDED.recorded_at',
        };

        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':id', $entry->id, PDO::PARAM_STR);
        $stmt->bindValue(':batch_id', $entry->batchId, PDO::PARAM_STR);
        $stmt->bindValue(':type', $entry->type->value, PDO::PARAM_STR);
        $stmt->bindValue(':summary', $entry->summary, PDO::PARAM_STR);
        $stmt->bindValue(
            ':duration_ms',
            $entry->durationMs === null ? null : sprintf('%.6F', $entry->durationMs),
            $entry->durationMs === null ? PDO::PARAM_NULL : PDO::PARAM_STR,
        );
        $stmt->bindValue(':status', $entry->status, $entry->status === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':payload', json_encode($entry->payload, $flags), PDO::PARAM_STR);
        $stmt->bindValue(':tags', json_encode($entry->tags, $flags), PDO::PARAM_STR);
        $stmt->bindValue(':recorded_at', sprintf('%.6F', $entry->recordedAt), PDO::PARAM_STR);
        $stmt->execute();
    }

    public function recent(?EntryType $type = null, int $limit = 50, ?string $tag = null): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Limit must be at least 1.');
        }

        $table = $this->quoteTable();
        $sql = 'SELECT id, batch_id, type, summary, duration_ms, status, payload, tags, recorded_at '
            . "FROM {$table}";

        if ($type !== null) {
            $sql .= ' WHERE type = :type';
        }

        $sql .= ' ORDER BY recorded_at DESC, seq DESC';

        if ($tag === null) {
            $sql .= ' LIMIT :limit';
        }

        $stmt = $this->pdo->prepare($sql);
        if ($type !== null) {
            $stmt->bindValue(':type', $type->value, PDO::PARAM_STR);
        }
        if ($tag === null) {
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        }

        $stmt->execute();

        $entries = [];
        try {
            while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                if (!is_array($row)) {
                    continue;
                }

                $entry = self::hydrateRow($row);
                if ($tag !== null && !in_array($tag, $entry->tags, true)) {
                    continue;
                }

                $entries[] = $entry;
                if (count($entries) >= $limit) {
                    break;
                }
            }
        } finally {
            $stmt->closeCursor();
        }

        return $entries;
    }

    public function byBatch(string $batchId): array
    {
        $table = $this->quoteTable();
        $stmt = $this->pdo->prepare(
            'SELECT id, batch_id, type, summary, duration_ms, status, payload, tags, recorded_at '
            . "FROM {$table} "
            . 'WHERE batch_id = :batch_id '
            . 'ORDER BY recorded_at ASC, seq ASC'
        );
        $stmt->bindValue(':batch_id', $batchId, PDO::PARAM_STR);
        $stmt->execute();

        $entries = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $entries[] = self::hydrateRow($row);
            }
        }

        return $entries;
    }

    public function find(string $id): ?InspectorEntry
    {
        $table = $this->quoteTable();
        $stmt = $this->pdo->prepare(
            'SELECT id, batch_id, type, summary, duration_ms, status, payload, tags, recorded_at '
            . "FROM {$table} "
            . 'WHERE id = :id '
            . 'LIMIT 1'
        );
        $stmt->bindValue(':id', $id, PDO::PARAM_STR);
        $stmt->execute();

        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::hydrateRow($row) : null;
    }

    public function prune(int $olderThanTimestamp): int
    {
        $table = $this->quoteTable();
        $stmt = $this->pdo->prepare("DELETE FROM {$table} WHERE recorded_at < :cutoff");
        $stmt->bindValue(':cutoff', $olderThanTimestamp, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->rowCount();
    }

    public function clear(): void
    {
        $table = $this->quoteTable();
        $this->pdo->exec("DELETE FROM {$table}");
    }

    private function quoteTable(): string
    {
        return $this->driver === 'mysql' ? "`{$this->table}`" : "\"{$this->table}\"";
    }

    private static function assertTableName(string $table): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table) !== 1) {
            throw new InvalidArgumentException("Invalid inspector table name: '{$table}'.");
        }
    }

    /**
     * @param array<string,mixed> $row
     */
    private static function hydrateRow(array $row): InspectorEntry
    {
        $rawPayload = $row['payload'] ?? '[]';
        $payload = is_string($rawPayload) && $rawPayload !== '' ? json_decode($rawPayload, true) : [];
        if (!is_array($payload)) {
            $payload = [];
        }

        $rawTags = $row['tags'] ?? '[]';
        $tags = is_string($rawTags) && $rawTags !== '' ? json_decode($rawTags, true) : [];
        if (!is_array($tags)) {
            $tags = [];
        }

        return InspectorEntry::fromArray([
            'id' => $row['id'] ?? '',
            'batchId' => $row['batch_id'] ?? '',
            'type' => $row['type'] ?? '',
            'summary' => $row['summary'] ?? '',
            'durationMs' => $row['duration_ms'] ?? null,
            'status' => $row['status'] ?? null,
            'payload' => $payload,
            'tags' => $tags,
            'recordedAt' => $row['recorded_at'] ?? 0.0,
        ]);
    }
}
