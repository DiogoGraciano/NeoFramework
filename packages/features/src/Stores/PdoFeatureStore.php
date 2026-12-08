<?php
declare(strict_types=1);

namespace NeoFramework\Features\Stores;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use NeoFramework\Features\FeatureStoreInterface;
use NeoFramework\Features\FeatureValue;
use PDO;

/**
 * Relational PDO feature store compatible with PostgreSQL, MySQL/MariaDB, and SQLite.
 */
final readonly class PdoFeatureStore implements FeatureStoreInterface
{
    private string $table;

    public function __construct(
        private PDO $pdo,
        string $table = 'neo_feature_flags',
    ) {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table) !== 1) {
            throw new InvalidArgumentException("Invalid feature store table name: '{$table}'.");
        }

        $this->table = $table;
    }

    public function ensureSchema(): void
    {
        foreach (self::schemaStatements($this->driver(), $this->table) as $sql) {
            $this->pdo->exec($sql);
        }
    }

    /**
     * Returns portable DDL statements for pgsql, mysql, and sqlite.
     *
     * @return list<string>
     */
    public static function schemaStatements(string $driver = 'pgsql', string $table = 'neo_feature_flags'): array
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table) !== 1) {
            throw new InvalidArgumentException("Invalid feature store table name: '{$table}'.");
        }

        $driver = strtolower($driver);
        $quotedTable = $driver === 'mysql' ? "`{$table}`" : "\"{$table}\"";
        $scopeIndex = "{$table}_scope_idx";

        if ($driver === 'mysql') {
            return [
                "CREATE TABLE IF NOT EXISTS {$quotedTable} ("
                . 'feature VARCHAR(191) NOT NULL, '
                . 'scope_key VARCHAR(191) NOT NULL, '
                . 'value JSON NOT NULL, '
                . 'updated_at VARCHAR(40) NOT NULL, '
                . 'PRIMARY KEY (feature, scope_key), '
                . "INDEX `{$scopeIndex}` (scope_key)"
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ];
        }

        if ($driver === 'pgsql') {
            return [
                "CREATE TABLE IF NOT EXISTS {$quotedTable} ("
                . 'feature VARCHAR(191) NOT NULL, '
                . 'scope_key VARCHAR(191) NOT NULL, '
                . 'value JSONB NOT NULL, '
                . 'updated_at VARCHAR(40) NOT NULL, '
                . 'PRIMARY KEY (feature, scope_key)'
                . ')',
                "CREATE INDEX IF NOT EXISTS \"{$scopeIndex}\" ON {$quotedTable} (scope_key)",
            ];
        }

        return [
            "CREATE TABLE IF NOT EXISTS {$quotedTable} ("
            . 'feature TEXT NOT NULL, '
            . 'scope_key TEXT NOT NULL, '
            . 'value TEXT NOT NULL, '
            . 'updated_at TEXT NOT NULL, '
            . 'PRIMARY KEY (feature, scope_key)'
            . ')',
            "CREATE INDEX IF NOT EXISTS \"{$scopeIndex}\" ON {$quotedTable} (scope_key)",
        ];
    }

    public function get(string $feature, string $scopeKey): ?FeatureValue
    {
        $table = $this->quoteTable();
        $stmt = $this->pdo->prepare(
            "SELECT value FROM {$table} WHERE feature = :feature AND scope_key = :scope_key LIMIT 1"
        );
        $stmt->execute([
            ':feature' => $feature,
            ':scope_key' => $scopeKey,
        ]);

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !array_key_exists('value', $row)) {
            return null;
        }

        return new FeatureValue(self::decodeValue($row['value']));
    }

    public function set(string $feature, string $scopeKey, mixed $value): void
    {
        $raw = $value instanceof FeatureValue ? $value->value : $value;
        $encoded = json_encode($raw, JSON_THROW_ON_ERROR);
        $updatedAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');

        $table = $this->quoteTable();
        $sql = match ($this->driver()) {
            'mysql' => "INSERT INTO {$table} (feature, scope_key, value, updated_at) "
                . 'VALUES (:feature, :scope_key, :value, :updated_at) '
                . 'ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = VALUES(updated_at)',
            default => "INSERT INTO {$table} (feature, scope_key, value, updated_at) "
                . 'VALUES (:feature, :scope_key, :value, :updated_at) '
                . 'ON CONFLICT (feature, scope_key) DO UPDATE SET value = EXCLUDED.value, updated_at = EXCLUDED.updated_at',
        };

        $this->pdo->prepare($sql)->execute([
            ':feature' => $feature,
            ':scope_key' => $scopeKey,
            ':value' => $encoded,
            ':updated_at' => $updatedAt,
        ]);
    }

    public function delete(string $feature, string $scopeKey): void
    {
        $table = $this->quoteTable();
        $this->pdo->prepare(
            "DELETE FROM {$table} WHERE feature = :feature AND scope_key = :scope_key"
        )->execute([
            ':feature' => $feature,
            ':scope_key' => $scopeKey,
        ]);
    }

    public function purge(?string $feature = null): void
    {
        $table = $this->quoteTable();
        if ($feature === null) {
            $this->pdo->exec("DELETE FROM {$table}");

            return;
        }

        $this->pdo->prepare("DELETE FROM {$table} WHERE feature = :feature")->execute([
            ':feature' => $feature,
        ]);
    }

    /** @return array<string,mixed> */
    public function allForScope(string $scopeKey): array
    {
        $table = $this->quoteTable();
        $stmt = $this->pdo->prepare(
            "SELECT feature, value FROM {$table} WHERE scope_key = :scope_key ORDER BY feature ASC"
        );
        $stmt->execute([':scope_key' => $scopeKey]);

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $result = [];
        foreach ($rows as $row) {
            if (!isset($row['feature']) || !array_key_exists('value', $row)) {
                continue;
            }
            $result[(string) $row['feature']] = self::decodeValue($row['value']);
        }

        return $result;
    }

    private function driver(): string
    {
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        return is_string($driver) ? strtolower($driver) : 'pgsql';
    }

    private function quoteTable(): string
    {
        return $this->driver() === 'mysql' ? "`{$this->table}`" : "\"{$this->table}\"";
    }

    private static function decodeValue(mixed $raw): mixed
    {
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }
}
