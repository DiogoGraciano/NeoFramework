<?php
declare(strict_types=1);

namespace NeoFramework\Core\Auth;

/**
 * Persistent PDO implementation of TokenRepositoryInterface.
 *
 * Compatible with PostgreSQL, MySQL/MariaDB, and SQLite without coupling Core
 * to any ORM. Tokens are stored strictly as SHA-256 hex digests.
 */
final readonly class PdoTokenRepository implements TokenRepositoryInterface
{
    private string $table;

    public function __construct(
        private \PDO $pdo,
        string $table = 'auth_access_tokens',
    ) {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table) !== 1) {
            throw new \InvalidArgumentException("Invalid token repository table name: '{$table}'.");
        }
        $this->table = $table;
    }

    public function findByHash(string $hash): ?AccessToken
    {
        $table = $this->quoteTable();
        $stmt = $this->pdo->prepare(
            "SELECT token_hash, identity_id, scopes, expires_at, revoked_at FROM {$table} WHERE token_hash = :hash LIMIT 1"
        );
        $stmt->execute([':hash' => $hash]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        $storedHash = (string) ($row['token_hash'] ?? '');
        if (!hash_equals($storedHash, $hash)) {
            return null;
        }

        return new AccessToken(
            hash: $storedHash,
            identityId: (string) ($row['identity_id'] ?? ''),
            expiresAt: self::parseTimestamp((string) ($row['expires_at'] ?? '')),
            scopes: self::decodeScopes($row['scopes'] ?? null),
            revokedAt: isset($row['revoked_at']) && $row['revoked_at'] !== ''
                ? self::parseTimestamp((string) $row['revoked_at'])
                : null,
        );
    }

    public function save(AccessToken $token): void
    {
        $table = $this->quoteTable();
        $driver = $this->driver();
        $params = [
            ':hash' => $token->hash,
            ':identity_id' => $token->identityId,
            ':scopes' => json_encode(array_values($token->scopes), JSON_THROW_ON_ERROR),
            ':expires_at' => self::formatTimestamp($token->expiresAt),
            ':revoked_at' => $token->revokedAt !== null ? self::formatTimestamp($token->revokedAt) : null,
        ];

        $sql = match ($driver) {
            'mysql' => "INSERT INTO {$table} (token_hash, identity_id, scopes, expires_at, revoked_at) "
                . "VALUES (:hash, :identity_id, :scopes, :expires_at, :revoked_at) "
                . "ON DUPLICATE KEY UPDATE identity_id = VALUES(identity_id), scopes = VALUES(scopes), "
                . "expires_at = VALUES(expires_at), revoked_at = VALUES(revoked_at)",
            default => "INSERT INTO {$table} (token_hash, identity_id, scopes, expires_at, revoked_at) "
                . "VALUES (:hash, :identity_id, :scopes, :expires_at, :revoked_at) "
                . "ON CONFLICT (token_hash) DO UPDATE SET identity_id = EXCLUDED.identity_id, "
                . "scopes = EXCLUDED.scopes, expires_at = EXCLUDED.expires_at, revoked_at = EXCLUDED.revoked_at",
        };

        $this->pdo->prepare($sql)->execute($params);
    }

    public function revokeByHash(string $hash, \DateTimeImmutable $at): void
    {
        $table = $this->quoteTable();
        $stmt = $this->pdo->prepare(
            "UPDATE {$table} SET revoked_at = :revoked_at WHERE token_hash = :hash AND revoked_at IS NULL"
        );
        $stmt->execute([
            ':revoked_at' => self::formatTimestamp($at),
            ':hash' => $hash,
        ]);
    }

    public function revokeAllForIdentity(string $identityId, \DateTimeImmutable $at): int
    {
        $table = $this->quoteTable();
        $stmt = $this->pdo->prepare(
            "UPDATE {$table} SET revoked_at = :revoked_at WHERE identity_id = :identity_id AND revoked_at IS NULL"
        );
        $stmt->execute([
            ':revoked_at' => self::formatTimestamp($at),
            ':identity_id' => $identityId,
        ]);

        return $stmt->rowCount();
    }

    public function pruneExpired(\DateTimeImmutable $before): int
    {
        $table = $this->quoteTable();
        $stmt = $this->pdo->prepare("DELETE FROM {$table} WHERE expires_at <= :before");
        $stmt->execute([':before' => self::formatTimestamp($before)]);

        return $stmt->rowCount();
    }

    /** Creates the backing table if it does not already exist. */
    public function ensureTable(): void
    {
        foreach (self::schemaStatements($this->driver(), $this->table) as $sql) {
            $this->pdo->exec($sql);
        }
    }

    /**
     * Returns portable DDL statements for the token store (pgsql, mysql, sqlite).
     *
     * @return list<string>
     */
    public static function schemaStatements(string $driver = 'pgsql', string $table = 'auth_access_tokens'): array
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table) !== 1) {
            throw new \InvalidArgumentException("Invalid token repository table name: '{$table}'.");
        }

        $q = $driver === 'mysql' ? "`{$table}`" : "\"{$table}\"";
        $idxName = "{$table}_identity_idx";
        $idxExp = "{$table}_expires_idx";

        if ($driver === 'mysql') {
            return [
                "CREATE TABLE IF NOT EXISTS {$q} ("
                . "token_hash CHAR(64) NOT NULL PRIMARY KEY, "
                . "identity_id VARCHAR(191) NOT NULL, "
                . "scopes TEXT NOT NULL, "
                . "expires_at VARCHAR(40) NOT NULL, "
                . "revoked_at VARCHAR(40) NULL, "
                . "INDEX `{$idxName}` (identity_id), "
                . "INDEX `{$idxExp}` (expires_at)"
                . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            ];
        }

        return [
            "CREATE TABLE IF NOT EXISTS {$q} ("
            . "token_hash VARCHAR(64) NOT NULL PRIMARY KEY, "
            . "identity_id VARCHAR(191) NOT NULL, "
            . "scopes TEXT NOT NULL, "
            . "expires_at VARCHAR(40) NOT NULL, "
            . "revoked_at VARCHAR(40) NULL"
            . ")",
            "CREATE INDEX IF NOT EXISTS \"{$idxName}\" ON {$q} (identity_id)",
            "CREATE INDEX IF NOT EXISTS \"{$idxExp}\" ON {$q} (expires_at)",
        ];
    }

    private function driver(): string
    {
        $driver = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);

        return is_string($driver) ? strtolower($driver) : 'pgsql';
    }

    private function quoteTable(): string
    {
        return $this->driver() === 'mysql' ? "`{$this->table}`" : "\"{$this->table}\"";
    }

    private static function formatTimestamp(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }

    private static function parseTimestamp(string $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
    }

    /** @return list<string> */
    private static function decodeScopes(mixed $raw): array
    {
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        return array_values(array_filter($decoded, static fn (mixed $v): bool => is_string($v) && $v !== ''));
    }
}
