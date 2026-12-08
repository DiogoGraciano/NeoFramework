<?php
declare(strict_types=1);

namespace NeoFramework\Webhooks\Outgoing;

use InvalidArgumentException;
use PDO;

final readonly class PdoDeliveryStore implements DeliveryStoreInterface
{
    private string $driver;
    private string $table;

    public function __construct(
        private PDO $pdo,
        string $table = 'neo_webhook_deliveries',
    ) {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table) !== 1) {
            throw new InvalidArgumentException("Invalid delivery store table name: '{$table}'.");
        }

        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $normalizedDriver = is_string($driver) ? strtolower($driver) : '';
        if (!in_array($normalizedDriver, ['pgsql', 'mysql', 'sqlite'], true)) {
            throw new InvalidArgumentException("Unsupported PDO driver for PdoDeliveryStore: '{$normalizedDriver}'.");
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
     * @return list<string>
     */
    public static function schemaStatements(string $driver = 'pgsql', string $table = 'neo_webhook_deliveries'): array
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table) !== 1) {
            throw new InvalidArgumentException("Invalid delivery store table name: '{$table}'.");
        }

        $driver = strtolower($driver);
        if (!in_array($driver, ['pgsql', 'mysql', 'sqlite'], true)) {
            throw new InvalidArgumentException("Unsupported PDO driver for PdoDeliveryStore: '{$driver}'.");
        }

        $quotedTable = $driver === 'mysql' ? "`{$table}`" : "\"{$table}\"";
        $indexName = "{$table}_subscription_delivered_idx";

        if ($driver === 'mysql') {
            return [
                "CREATE TABLE IF NOT EXISTS {$quotedTable} ("
                . 'seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, '
                . 'id VARCHAR(191) NOT NULL, '
                . 'subscription_id VARCHAR(191) NOT NULL, '
                . 'event VARCHAR(191) NOT NULL, '
                . 'url TEXT NOT NULL, '
                . 'attempt INT NOT NULL, '
                . 'status_code INT NULL, '
                . 'response_body MEDIUMTEXT NULL, '
                . 'succeeded TINYINT(1) NOT NULL, '
                . 'error TEXT NULL, '
                . 'delivered_at BIGINT NOT NULL, '
                . "INDEX `{$indexName}` (subscription_id, delivered_at, seq)"
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ];
        }

        if ($driver === 'pgsql') {
            return [
                "CREATE TABLE IF NOT EXISTS {$quotedTable} ("
                . 'seq BIGSERIAL PRIMARY KEY, '
                . 'id VARCHAR(191) NOT NULL, '
                . 'subscription_id VARCHAR(191) NOT NULL, '
                . 'event VARCHAR(191) NOT NULL, '
                . 'url TEXT NOT NULL, '
                . 'attempt INTEGER NOT NULL, '
                . 'status_code INTEGER NULL, '
                . 'response_body TEXT NULL, '
                . 'succeeded BOOLEAN NOT NULL, '
                . 'error TEXT NULL, '
                . 'delivered_at BIGINT NOT NULL'
                . ')',
                "CREATE INDEX IF NOT EXISTS \"{$indexName}\" ON {$quotedTable} (subscription_id, delivered_at, seq)",
            ];
        }

        return [
            "CREATE TABLE IF NOT EXISTS {$quotedTable} ("
            . 'seq INTEGER PRIMARY KEY AUTOINCREMENT, '
            . 'id TEXT NOT NULL, '
            . 'subscription_id TEXT NOT NULL, '
            . 'event TEXT NOT NULL, '
            . 'url TEXT NOT NULL, '
            . 'attempt INTEGER NOT NULL, '
            . 'status_code INTEGER NULL, '
            . 'response_body TEXT NULL, '
            . 'succeeded INTEGER NOT NULL, '
            . 'error TEXT NULL, '
            . 'delivered_at INTEGER NOT NULL'
            . ')',
            "CREATE INDEX IF NOT EXISTS \"{$indexName}\" ON {$quotedTable} (subscription_id, delivered_at, seq)",
        ];
    }

    public function record(WebhookDelivery $delivery): void
    {
        $table = $this->quoteTable();
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$table} (id, subscription_id, event, url, attempt, status_code, response_body, succeeded, error, delivered_at) "
            . 'VALUES (:id, :subscription_id, :event, :url, :attempt, :status_code, :response_body, :succeeded, :error, :delivered_at)'
        );

        $stmt->bindValue(':id', $delivery->id, PDO::PARAM_STR);
        $stmt->bindValue(':subscription_id', $delivery->subscriptionId, PDO::PARAM_STR);
        $stmt->bindValue(':event', $delivery->event, PDO::PARAM_STR);
        $stmt->bindValue(':url', $delivery->url, PDO::PARAM_STR);
        $stmt->bindValue(':attempt', $delivery->attempt, PDO::PARAM_INT);
        $stmt->bindValue(':status_code', $delivery->statusCode, $delivery->statusCode === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':response_body', $delivery->responseBody, $delivery->responseBody === null ? PDO::PARAM_NULL : PDO::PARAM_STR);

        if ($this->driver === 'pgsql') {
            $stmt->bindValue(':succeeded', $delivery->succeeded, PDO::PARAM_BOOL);
        } else {
            $stmt->bindValue(':succeeded', $delivery->succeeded ? 1 : 0, PDO::PARAM_INT);
        }

        $stmt->bindValue(':error', $delivery->error, $delivery->error === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':delivered_at', $delivery->deliveredAt, PDO::PARAM_INT);

        $stmt->execute();
    }

    /**
     * @return list<WebhookDelivery>
     */
    public function forSubscription(string $subscriptionId, int $limit = 50): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Limit must be at least 1.');
        }

        $table = $this->quoteTable();
        $stmt = $this->pdo->prepare(
            "SELECT id, subscription_id, event, url, attempt, status_code, response_body, succeeded, error, delivered_at "
            . "FROM {$table} "
            . 'WHERE subscription_id = :subscription_id '
            . 'ORDER BY delivered_at DESC, seq DESC '
            . 'LIMIT :limit'
        );

        $stmt->bindValue(':subscription_id', $subscriptionId, PDO::PARAM_STR);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $deliveries = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $deliveries[] = new WebhookDelivery(
                id: (string) ($row['id'] ?? ''),
                subscriptionId: (string) ($row['subscription_id'] ?? ''),
                event: (string) ($row['event'] ?? ''),
                url: (string) ($row['url'] ?? ''),
                attempt: (int) ($row['attempt'] ?? 0),
                statusCode: isset($row['status_code']) ? (int) $row['status_code'] : null,
                responseBody: isset($row['response_body']) ? (string) $row['response_body'] : null,
                succeeded: filter_var($row['succeeded'] ?? false, FILTER_VALIDATE_BOOL),
                error: isset($row['error']) ? (string) $row['error'] : null,
                deliveredAt: (int) ($row['delivered_at'] ?? 0),
            );
        }

        return $deliveries;
    }

    private function quoteTable(): string
    {
        return $this->driver === 'mysql' ? "`{$this->table}`" : "\"{$this->table}\"";
    }
}
