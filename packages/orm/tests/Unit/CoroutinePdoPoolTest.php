<?php

declare(strict_types=1);

namespace Diogodg\Neoorm\Tests\Unit;

use Diogodg\Neoorm\Connection;
use Diogodg\Neoorm\CoroutinePdoPool;
use PDO;
use PHPUnit\Framework\TestCase;

final class CoroutinePdoPoolTest extends TestCase
{
    protected function tearDown(): void
    {
        Connection::usePool(null);
        Connection::close();
        parent::tearDown();
    }

    public function testInterleavedScopesReceiveDistinctPooledConnectionsAndReuseOnRelease(): void
    {
        $created = 0;
        $pool = new CoroutinePdoPool(
            static function () use (&$created): PDO {
                $created++;
                $pdo = new PDO('sqlite::memory:');
                $pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT)');

                return $pdo;
            },
            maxSize: 4,
        );

        $currentCid = 101;
        Connection::usePool($pool, static function () use (&$currentCid): int {
            return $currentCid;
        });

        // Corrotina 101 abre transação e obtém a mesma conexão em chamadas subsequentes
        $pdo1a = Connection::getConnection();
        $pdo1b = Connection::getConnection();
        self::assertSame($pdo1a, $pdo1b);
        $pdo1a->beginTransaction();
        $pdo1a->exec("INSERT INTO items (name) VALUES ('uncommitted')");

        // Intercalação: corrotina 102 recebe outra conexão independente do pool
        $currentCid = 102;
        $pdo2 = Connection::getConnection();
        self::assertNotSame($pdo1a, $pdo2);
        self::assertSame(2, $created);
        self::assertTrue(Connection::isOpen());

        // Corrotina 101 termina: transação esquecida sofre rollback e conexão volta ao pool
        $currentCid = 101;
        Connection::resetAfterRequest();
        self::assertFalse($pdo1a->inTransaction());

        // Corrotina 103 reutiliza a conexão devolvida por 101 sem abrir nova conexão
        $currentCid = 103;
        $pdo3 = Connection::getConnection();
        self::assertSame($pdo1a, $pdo3);
        self::assertSame(2, $created);
        self::assertSame(0, (int) $pdo3->query('SELECT COUNT(*) FROM items')->fetchColumn());

        // Libera 102 e 103
        $currentCid = 102;
        Connection::resetAfterRequest();
        $currentCid = 103;
        Connection::resetAfterRequest();
        self::assertFalse(Connection::isOpen());
    }
}
