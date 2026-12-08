<?php
declare(strict_types=1);

namespace NeoFramework\QueueDatabase\Support;

use InvalidArgumentException;
use PDO;
use PDOException;
use Throwable;

/**
 * Utilitários internos de PDO compartilhados entre o driver de fila e o store de batches.
 *
 * @internal
 */
final class PdoHelper
{
    private function __construct()
    {
    }

    public static function detectDriver(PDO $pdo, string $context): string
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $normalized = is_string($driver) ? strtolower($driver) : '';

        return self::assertSupportedDriver($normalized, $context);
    }

    public static function assertSupportedDriver(string $driver, string $context): string
    {
        $normalized = strtolower($driver);
        if (!in_array($normalized, ['pgsql', 'mysql', 'sqlite'], true)) {
            throw new InvalidArgumentException("Unsupported PDO driver for {$context}: '{$normalized}'.");
        }

        return $normalized;
    }

    public static function assertValidIdentifier(string $identifier, string $context): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $identifier) !== 1) {
            throw new InvalidArgumentException("Invalid {$context} name: '{$identifier}'.");
        }
    }

    public static function quoteIdentifier(string $driver, string $identifier): string
    {
        return $driver === 'mysql' ? "`{$identifier}`" : "\"{$identifier}\"";
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function withTransaction(PDO $pdo, string $driver, callable $callback): mixed
    {
        if ($pdo->inTransaction()) {
            return $callback();
        }

        if ($driver === 'sqlite') {
            $pdo->exec('BEGIN IMMEDIATE');
        } else {
            $pdo->beginTransaction();
        }

        try {
            $result = $callback();

            if ($driver === 'sqlite') {
                $pdo->exec('COMMIT');
            } else {
                $pdo->commit();
            }

            return $result;
        } catch (Throwable $e) {
            try {
                if ($driver === 'sqlite') {
                    $pdo->exec('ROLLBACK');
                } else {
                    $pdo->rollBack();
                }
            } catch (PDOException) {
            }

            throw $e;
        }
    }
}
