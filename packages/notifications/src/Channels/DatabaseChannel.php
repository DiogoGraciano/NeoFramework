<?php
declare(strict_types=1);

namespace NeoFramework\Notifications\Channels;

use InvalidArgumentException;
use JsonException;
use NeoFramework\Core\RateLimit\ClockInterface;
use NeoFramework\Core\RateLimit\SystemClock;
use NeoFramework\Core\Support\Id;
use NeoFramework\Notifications\Contracts\NotifiableInterface;
use NeoFramework\Notifications\Contracts\NotificationChannelInterface;
use NeoFramework\Notifications\Contracts\NotificationInterface;
use NeoFramework\Notifications\Exceptions\NotificationException;
use NeoFramework\Notifications\Messages\DatabaseMessage;
use PDO;
use PDOException;

/** Canal persistente de notificações via PDO compatível com PostgreSQL, MySQL/MariaDB e SQLite. */
final class DatabaseChannel implements NotificationChannelInterface
{
    private readonly string $table;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ClockInterface $clock = new SystemClock(),
        string $table = 'neo_notifications',
    ) {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table) !== 1) {
            throw new InvalidArgumentException("Invalid notifications table name: '{$table}'.");
        }

        $this->table = $table;
    }

    public function ensureSchema(): void
    {
        try {
            foreach (self::schemaStatements($this->driver(), $this->table) as $sql) {
                $this->pdo->exec($sql);
            }
        } catch (PDOException $e) {
            throw new NotificationException('Failed to initialize notifications database schema: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Gera DDL portável para `pgsql`, `mysql` e `sqlite`.
     *
     * @return list<string>
     */
    public static function schemaStatements(string $driver = 'pgsql', string $table = 'neo_notifications'): array
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table) !== 1) {
            throw new InvalidArgumentException("Invalid notifications table name: '{$table}'.");
        }

        $driver = strtolower($driver);
        $quotedTable = $driver === 'mysql' ? "`{$table}`" : "\"{$table}\"";
        $notifiableIndex = "{$table}_notifiable_idx";

        if ($driver === 'mysql') {
            return [
                "CREATE TABLE IF NOT EXISTS {$quotedTable} ("
                . 'id VARCHAR(64) NOT NULL PRIMARY KEY, '
                . 'notifiable_id VARCHAR(191) NOT NULL, '
                . 'type VARCHAR(191) NOT NULL, '
                . 'data JSON NOT NULL, '
                . 'read_at BIGINT NULL, '
                . 'created_at BIGINT NOT NULL, '
                . "INDEX `{$notifiableIndex}` (notifiable_id, read_at, created_at)"
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ];
        }

        if ($driver === 'pgsql') {
            return [
                "CREATE TABLE IF NOT EXISTS {$quotedTable} ("
                . 'id VARCHAR(64) NOT NULL PRIMARY KEY, '
                . 'notifiable_id VARCHAR(191) NOT NULL, '
                . 'type VARCHAR(191) NOT NULL, '
                . 'data JSONB NOT NULL, '
                . 'read_at BIGINT NULL, '
                . 'created_at BIGINT NOT NULL'
                . ')',
                "CREATE INDEX IF NOT EXISTS \"{$notifiableIndex}\" ON {$quotedTable} (notifiable_id, read_at, created_at)",
            ];
        }

        return [
            "CREATE TABLE IF NOT EXISTS {$quotedTable} ("
            . 'id TEXT NOT NULL PRIMARY KEY, '
            . 'notifiable_id TEXT NOT NULL, '
            . 'type TEXT NOT NULL, '
            . 'data TEXT NOT NULL, '
            . 'read_at INTEGER NULL, '
            . 'created_at INTEGER NOT NULL'
            . ')',
            "CREATE INDEX IF NOT EXISTS \"{$notifiableIndex}\" ON {$quotedTable} (notifiable_id, read_at, created_at)",
        ];
    }

    public function send(NotifiableInterface $notifiable, NotificationInterface $notification): void
    {
        $callback = [$notification, 'toDatabase'];
        if (!is_callable($callback)) {
            throw new NotificationException(sprintf(
                'Notification "%s" must implement a public toDatabase() method for the database channel.',
                $notification::class,
            ));
        }

        $message = $callback($notifiable);
        if (!$message instanceof DatabaseMessage) {
            throw new NotificationException(sprintf(
                'Notification "%s"::toDatabase() must return an instance of %s.',
                $notification::class,
                DatabaseMessage::class,
            ));
        }

        $route = $notifiable->routeNotificationFor('database');
        $notifiableId = is_string($route) && $route !== '' ? $route : $notifiable->notifiableId();

        if ($notifiableId === '') {
            throw new NotificationException('Notifiable ID cannot be empty for the database channel.');
        }

        if ($message->type === '') {
            throw new NotificationException('DatabaseMessage type cannot be empty.');
        }

        $id = $message->id !== null && $message->id !== '' ? $message->id : Id::randomHex(16);

        try {
            $encodedData = json_encode($message->data, JSON_THROW_ON_ERROR);
            $table = $this->quoteTable();
            $stmt = $this->pdo->prepare(
                "INSERT INTO {$table} (id, notifiable_id, type, data, read_at, created_at) "
                . 'VALUES (:id, :notifiable_id, :type, :data, NULL, :created_at)'
            );
            $stmt->bindValue(':id', $id, PDO::PARAM_STR);
            $stmt->bindValue(':notifiable_id', $notifiableId, PDO::PARAM_STR);
            $stmt->bindValue(':type', $message->type, PDO::PARAM_STR);
            $stmt->bindValue(':data', $encodedData, PDO::PARAM_STR);
            $stmt->bindValue(':created_at', $this->clock->now(), PDO::PARAM_INT);
            $stmt->execute();
        } catch (JsonException | PDOException $e) {
            throw new NotificationException('Failed to persist database notification: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function unread(string $notifiableId, int $limit = 50): array
    {
        return $this->fetchNotifications($notifiableId, onlyUnread: true, limit: $limit);
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function allFor(string $notifiableId, int $limit = 50): array
    {
        return $this->fetchNotifications($notifiableId, onlyUnread: false, limit: $limit);
    }

    public function markAsRead(string $id, string $notifiableId): bool
    {
        if ($id === '' || $notifiableId === '') {
            return false;
        }

        try {
            $table = $this->quoteTable();
            $stmt = $this->pdo->prepare(
                "UPDATE {$table} SET read_at = :read_at WHERE id = :id AND notifiable_id = :notifiable_id AND read_at IS NULL"
            );
            $stmt->bindValue(':read_at', $this->clock->now(), PDO::PARAM_INT);
            $stmt->bindValue(':id', $id, PDO::PARAM_STR);
            $stmt->bindValue(':notifiable_id', $notifiableId, PDO::PARAM_STR);
            $stmt->execute();

            return $stmt->rowCount() > 0;
        } catch (PDOException $e) {
            throw new NotificationException('Failed to mark notification as read: ' . $e->getMessage(), 0, $e);
        }
    }

    public function markAllAsRead(string $notifiableId): int
    {
        if ($notifiableId === '') {
            return 0;
        }

        try {
            $table = $this->quoteTable();
            $stmt = $this->pdo->prepare(
                "UPDATE {$table} SET read_at = :read_at WHERE notifiable_id = :notifiable_id AND read_at IS NULL"
            );
            $stmt->bindValue(':read_at', $this->clock->now(), PDO::PARAM_INT);
            $stmt->bindValue(':notifiable_id', $notifiableId, PDO::PARAM_STR);
            $stmt->execute();

            return $stmt->rowCount();
        } catch (PDOException $e) {
            throw new NotificationException('Failed to mark notifications as read: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function fetchNotifications(string $notifiableId, bool $onlyUnread, int $limit): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Query limit must be at least 1.');
        }

        if ($notifiableId === '') {
            return [];
        }

        try {
            $table = $this->quoteTable();
            $unreadClause = $onlyUnread ? ' AND read_at IS NULL' : '';
            $stmt = $this->pdo->prepare(
                "SELECT id, notifiable_id, type, data, read_at, created_at FROM {$table} "
                . "WHERE notifiable_id = :notifiable_id{$unreadClause} "
                . 'ORDER BY created_at DESC, id DESC LIMIT :limit'
            );
            $stmt->bindValue(':notifiable_id', $notifiableId, PDO::PARAM_STR);
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->execute();

            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            throw new NotificationException('Failed to query database notifications: ' . $e->getMessage(), 0, $e);
        }

        $notifications = [];
        foreach ($rows as $row) {
            $notifications[] = [
                'id' => (string) ($row['id'] ?? ''),
                'notifiable_id' => (string) ($row['notifiable_id'] ?? ''),
                'type' => (string) ($row['type'] ?? ''),
                'data' => self::decodeData($row['data'] ?? null),
                'read_at' => $row['read_at'] !== null ? (int) $row['read_at'] : null,
                'created_at' => (int) ($row['created_at'] ?? 0),
            ];
        }

        return $notifications;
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

    /**
     * @return array<string,mixed>
     */
    private static function decodeData(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }

        if (!is_string($raw) || $raw === '') {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new NotificationException('Failed to decode stored notification payload: ' . $e->getMessage(), 0, $e);
        }

        return is_array($decoded) ? $decoded : [];
    }
}
