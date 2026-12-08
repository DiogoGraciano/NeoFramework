<?php
declare(strict_types=1);

namespace NeoFramework\Lock\Stores;

use InvalidArgumentException;
use NeoFramework\Core\RateLimit\ClockInterface;
use NeoFramework\Core\RateLimit\SystemClock;
use NeoFramework\Lock\Exceptions\LockException;
use NeoFramework\Lock\LockStoreInterface;
use PDO;
use PDOException;
use Throwable;

/**
 * Store de locks via PDO com detecção automática de driver.
 *
 * - `pgsql`: `pg_try_advisory_lock` / `pg_advisory_unlock` com identificador
 *   de 64 bits e rastreio de dono/TTL em memória para evitar reentrância na
 *   mesma conexão PDO.
 * - `mysql`: `GET_LOCK` / `RELEASE_LOCK` com chave SHA-256 (64 chars) e
 *   rastreio de dono/TTL em memória.
 * - `sqlite`: tabela transacional `neo_locks` com `BEGIN IMMEDIATE`.
 */
final class PdoAdvisoryLockStore implements LockStoreInterface
{
    private readonly string $driver;

    private bool $schemaEnsured = false;

    /** @var array<string, array{owner: string, expiresAt: int}> */
    private array $advisoryLocks = [];

    public function __construct(
        private readonly PDO $pdo,
        private readonly ClockInterface $clock = new SystemClock(),
    ) {
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $this->driver = is_string($driver) ? strtolower($driver) : '';

        if (!in_array($this->driver, ['pgsql', 'mysql', 'sqlite'], true)) {
            throw new InvalidArgumentException("Unsupported PDO driver for PdoAdvisoryLockStore: {$this->driver}");
        }
    }

    public function ensureSchema(): void
    {
        if ($this->driver !== 'sqlite' || $this->schemaEnsured) {
            return;
        }

        try {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS neo_locks ('
                . '"key" TEXT PRIMARY KEY, '
                . 'owner TEXT NOT NULL, '
                . 'expires_at INTEGER NOT NULL'
                . ')'
            );
            $this->schemaEnsured = true;
        } catch (PDOException $e) {
            throw new LockException('Failed to initialize SQLite lock schema: ' . $e->getMessage(), 0, $e);
        }
    }

    public function acquire(string $key, string $owner, int $ttlSeconds): bool
    {
        if ($key === '') {
            throw new InvalidArgumentException('Lock key cannot be empty.');
        }
        if ($owner === '') {
            throw new InvalidArgumentException('Lock owner cannot be empty.');
        }
        if ($ttlSeconds < 1) {
            throw new InvalidArgumentException('Lock TTL must be at least 1 second.');
        }

        if ($this->driver === 'sqlite') {
            return $this->sqliteAcquire($key, $owner, $ttlSeconds);
        }

        return $this->advisoryAcquire($key, $owner, $ttlSeconds);
    }

    public function release(string $key, string $owner): bool
    {
        if ($key === '' || $owner === '') {
            return false;
        }

        if ($this->driver === 'sqlite') {
            return $this->sqliteRelease($key, $owner);
        }

        return $this->advisoryRelease($key, $owner);
    }

    public function forceRelease(string $key): void
    {
        if ($key === '') {
            return;
        }

        if ($this->driver === 'sqlite') {
            $this->sqliteForceRelease($key);

            return;
        }

        $this->advisoryForceRelease($key);
    }

    public function refresh(string $key, string $owner, int $ttlSeconds): bool
    {
        if ($ttlSeconds < 1) {
            throw new InvalidArgumentException('Lock TTL must be at least 1 second.');
        }
        if ($key === '' || $owner === '') {
            return false;
        }

        if ($this->driver === 'sqlite') {
            return $this->sqliteRefresh($key, $owner, $ttlSeconds);
        }

        return $this->advisoryRefresh($key, $owner, $ttlSeconds);
    }

    public function ownerOf(string $key): ?string
    {
        if ($key === '') {
            return null;
        }

        if ($this->driver === 'sqlite') {
            return $this->sqliteOwnerOf($key);
        }

        $this->purgeExpiredAdvisory($key);

        return $this->advisoryLocks[$key]['owner'] ?? null;
    }

    private function sqliteAcquire(string $key, string $owner, int $ttlSeconds): bool
    {
        return $this->withSqliteTransaction(function () use ($key, $owner, $ttlSeconds): bool {
            $now = $this->clock->now();
            $expiresAt = $now + $ttlSeconds;

            $stmt = $this->pdo->prepare('SELECT owner, expires_at FROM neo_locks WHERE "key" = :key');
            $stmt->execute([':key' => $key]);
            /** @var array{owner: string, expires_at: int|string}|false $row */
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($row !== false) {
                if ((int) $row['expires_at'] > $now) {
                    return false;
                }

                $update = $this->pdo->prepare('UPDATE neo_locks SET owner = :owner, expires_at = :expiresAt WHERE "key" = :key');
                $update->execute([
                    ':owner' => $owner,
                    ':expiresAt' => $expiresAt,
                    ':key' => $key,
                ]);

                return true;
            }

            $insert = $this->pdo->prepare('INSERT INTO neo_locks ("key", owner, expires_at) VALUES (:key, :owner, :expiresAt)');
            $insert->execute([
                ':key' => $key,
                ':owner' => $owner,
                ':expiresAt' => $expiresAt,
            ]);

            return true;
        });
    }

    private function sqliteRelease(string $key, string $owner): bool
    {
        return $this->withSqliteTransaction(function () use ($key, $owner): bool {
            $now = $this->clock->now();
            $stmt = $this->pdo->prepare('DELETE FROM neo_locks WHERE "key" = :key AND owner = :owner AND expires_at > :now');
            $stmt->execute([
                ':key' => $key,
                ':owner' => $owner,
                ':now' => $now,
            ]);

            return $stmt->rowCount() > 0;
        });
    }

    private function sqliteForceRelease(string $key): void
    {
        $this->withSqliteTransaction(function () use ($key): void {
            $stmt = $this->pdo->prepare('DELETE FROM neo_locks WHERE "key" = :key');
            $stmt->execute([':key' => $key]);
        });
    }

    private function sqliteRefresh(string $key, string $owner, int $ttlSeconds): bool
    {
        return $this->withSqliteTransaction(function () use ($key, $owner, $ttlSeconds): bool {
            $now = $this->clock->now();
            $stmt = $this->pdo->prepare('UPDATE neo_locks SET expires_at = :expiresAt WHERE "key" = :key AND owner = :owner AND expires_at > :now');
            $stmt->execute([
                ':expiresAt' => $now + $ttlSeconds,
                ':key' => $key,
                ':owner' => $owner,
                ':now' => $now,
            ]);

            return $stmt->rowCount() > 0;
        });
    }

    private function sqliteOwnerOf(string $key): ?string
    {
        $this->ensureSchema();

        try {
            $stmt = $this->pdo->prepare('SELECT owner FROM neo_locks WHERE "key" = :key AND expires_at > :now');
            $stmt->execute([
                ':key' => $key,
                ':now' => $this->clock->now(),
            ]);
            /** @var mixed $owner */
            $owner = $stmt->fetchColumn();

            return is_string($owner) && $owner !== '' ? $owner : null;
        } catch (PDOException $e) {
            throw new LockException('SQLite lock ownerOf failed: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function withSqliteTransaction(callable $callback): mixed
    {
        $this->ensureSchema();

        try {
            if ($this->pdo->inTransaction()) {
                return $callback();
            }

            $this->pdo->exec('BEGIN IMMEDIATE');

            try {
                $result = $callback();
                $this->pdo->exec('COMMIT');

                return $result;
            } catch (Throwable $e) {
                try {
                    $this->pdo->exec('ROLLBACK');
                } catch (PDOException) {
                }

                throw $e;
            }
        } catch (PDOException $e) {
            throw new LockException('SQLite lock transaction failed: ' . $e->getMessage(), 0, $e);
        }
    }

    private function advisoryAcquire(string $key, string $owner, int $ttlSeconds): bool
    {
        $this->purgeExpiredAdvisory($key);
        if (isset($this->advisoryLocks[$key])) {
            return false;
        }

        try {
            $acquired = match ($this->driver) {
                'pgsql' => $this->pgTryLock($key),
                'mysql' => $this->mysqlTryLock($key),
                default => false,
            };
        } catch (PDOException $e) {
            throw new LockException('PDO advisory lock acquire failed: ' . $e->getMessage(), 0, $e);
        }

        if (!$acquired) {
            return false;
        }

        $this->advisoryLocks[$key] = [
            'owner' => $owner,
            'expiresAt' => $this->clock->now() + $ttlSeconds,
        ];

        return true;
    }

    private function advisoryRelease(string $key, string $owner): bool
    {
        $this->purgeExpiredAdvisory($key);
        if (!isset($this->advisoryLocks[$key]) || $this->advisoryLocks[$key]['owner'] !== $owner) {
            return false;
        }

        $this->advisoryForceRelease($key);

        return true;
    }

    private function advisoryForceRelease(string $key): void
    {
        unset($this->advisoryLocks[$key]);

        try {
            match ($this->driver) {
                'pgsql' => $this->pgUnlock($key),
                'mysql' => $this->mysqlUnlock($key),
                default => null,
            };
        } catch (PDOException $e) {
            throw new LockException('PDO advisory lock release failed: ' . $e->getMessage(), 0, $e);
        }
    }

    private function advisoryRefresh(string $key, string $owner, int $ttlSeconds): bool
    {
        $this->purgeExpiredAdvisory($key);
        if (!isset($this->advisoryLocks[$key]) || $this->advisoryLocks[$key]['owner'] !== $owner) {
            return false;
        }

        $this->advisoryLocks[$key]['expiresAt'] = $this->clock->now() + $ttlSeconds;

        return true;
    }

    private function purgeExpiredAdvisory(string $key): void
    {
        if (!isset($this->advisoryLocks[$key])) {
            return;
        }

        if ($this->advisoryLocks[$key]['expiresAt'] <= $this->clock->now()) {
            $this->advisoryForceRelease($key);
        }
    }

    private function pgTryLock(string $key): bool
    {
        $stmt = $this->pdo->prepare('SELECT pg_try_advisory_lock(:id)');
        $stmt->execute([':id' => $this->pgLockId($key)]);

        return (bool) $stmt->fetchColumn();
    }

    private function pgUnlock(string $key): void
    {
        $stmt = $this->pdo->prepare('SELECT pg_advisory_unlock(:id)');
        $stmt->execute([':id' => $this->pgLockId($key)]);
        $stmt->fetchColumn();
    }

    private function pgLockId(string $key): int
    {
        /** @var array{id: int}|false $unpacked */
        $unpacked = unpack('qid', substr(hash('sha256', $key, true), 0, 8));
        if ($unpacked === false) {
            throw new LockException('Failed to compute 64-bit PostgreSQL advisory lock identifier.');
        }

        return $unpacked['id'];
    }

    private function mysqlTryLock(string $key): bool
    {
        $stmt = $this->pdo->prepare('SELECT GET_LOCK(:name, 0)');
        $stmt->execute([':name' => hash('sha256', $key)]);

        return (int) $stmt->fetchColumn() === 1;
    }

    private function mysqlUnlock(string $key): void
    {
        $stmt = $this->pdo->prepare('SELECT RELEASE_LOCK(:name)');
        $stmt->execute([':name' => hash('sha256', $key)]);
        $stmt->fetchColumn();
    }
}
