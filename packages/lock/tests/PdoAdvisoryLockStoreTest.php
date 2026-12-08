<?php
declare(strict_types=1);

namespace NeoFramework\Lock\Tests;

use InvalidArgumentException;
use NeoFramework\Core\Testing\FakeClock;
use NeoFramework\Lock\Stores\PdoAdvisoryLockStore;
use PDO;
use PHPUnit\Framework\TestCase;

final class PdoAdvisoryLockStoreTest extends TestCase
{
    private ?string $sqliteFile = null;

    protected function tearDown(): void
    {
        if ($this->sqliteFile !== null && is_file($this->sqliteFile)) {
            @unlink($this->sqliteFile);
        }
    }

    public function testAcquireContentionOwnerCheckAndReleaseOnSqliteMemory(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $clock = new FakeClock(100);
        $store = new PdoAdvisoryLockStore($pdo, $clock);

        self::assertTrue($store->acquire('invoice:42', 'owner-a', 30));
        self::assertFalse($store->acquire('invoice:42', 'owner-b', 30));
        self::assertSame('owner-a', $store->ownerOf('invoice:42'));

        self::assertFalse($store->release('invoice:42', 'owner-b'));
        self::assertSame('owner-a', $store->ownerOf('invoice:42'));

        self::assertTrue($store->release('invoice:42', 'owner-a'));
        self::assertNull($store->ownerOf('invoice:42'));
        self::assertTrue($store->acquire('invoice:42', 'owner-b', 30));
    }

    public function testExpiryRefreshAndForceReleaseOnSqliteMemory(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $clock = new FakeClock(500);
        $store = new PdoAdvisoryLockStore($pdo, $clock);

        self::assertTrue($store->acquire('payout:9', 'owner-a', 10));
        self::assertFalse($store->refresh('payout:9', 'owner-b', 25));

        $clock->advance(5);
        self::assertTrue($store->refresh('payout:9', 'owner-a', 25));

        $clock->set(529);
        self::assertSame('owner-a', $store->ownerOf('payout:9'));

        $clock->set(530);
        self::assertNull($store->ownerOf('payout:9'));
        self::assertFalse($store->refresh('payout:9', 'owner-a', 25));
        self::assertFalse($store->release('payout:9', 'owner-a'));

        self::assertTrue($store->acquire('payout:9', 'owner-b', 60));
        $store->forceRelease('payout:9');
        self::assertNull($store->ownerOf('payout:9'));
    }

    public function testEnsureSchemaIsIdempotentAndCoordinatesAcrossSqliteConnections(): void
    {
        $this->sqliteFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'neoframework-pdo-lock-' . bin2hex(random_bytes(6)) . '.sqlite';

        $pdoA = new PDO('sqlite:' . $this->sqliteFile);
        $pdoA->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdoB = new PDO('sqlite:' . $this->sqliteFile);
        $pdoB->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $clock = new FakeClock(1_000);
        $storeA = new PdoAdvisoryLockStore($pdoA, $clock);
        $storeB = new PdoAdvisoryLockStore($pdoB, $clock);

        $storeA->ensureSchema();
        $storeA->ensureSchema();

        self::assertTrue($storeA->acquire('shared:job', 'conn-a', 30));
        self::assertFalse($storeB->acquire('shared:job', 'conn-b', 30));
        self::assertSame('conn-a', $storeB->ownerOf('shared:job'));

        self::assertTrue($storeA->release('shared:job', 'conn-a'));
        self::assertTrue($storeB->acquire('shared:job', 'conn-b', 30));
    }

    public function testWorksInsideExistingSqliteTransaction(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $store = new PdoAdvisoryLockStore($pdo, new FakeClock(100));
        $store->ensureSchema();

        $pdo->beginTransaction();
        self::assertTrue($store->acquire('tx:key', 'tx-owner', 30));
        self::assertSame('tx-owner', $store->ownerOf('tx:key'));
        self::assertTrue($store->release('tx:key', 'tx-owner'));
        $pdo->commit();

        self::assertNull($store->ownerOf('tx:key'));
    }

    public function testRejectsUnsupportedPdoDriver(): void
    {
        $pdo = $this->createStub(PDO::class);
        $pdo->method('getAttribute')->willReturn('sqlsrv');

        $this->expectException(InvalidArgumentException::class);
        new PdoAdvisoryLockStore($pdo);
    }
}
