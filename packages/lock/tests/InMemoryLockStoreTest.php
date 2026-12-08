<?php
declare(strict_types=1);

namespace NeoFramework\Lock\Tests;

use NeoFramework\Core\Testing\FakeClock;
use NeoFramework\Lock\Stores\InMemoryLockStore;
use PHPUnit\Framework\TestCase;

final class InMemoryLockStoreTest extends TestCase
{
    public function testAcquireExpiresAccordingToInjectedClockAndAllowsReacquire(): void
    {
        $clock = new FakeClock(1_000);
        $store = new InMemoryLockStore($clock);

        self::assertTrue($store->acquire('job:alpha', 'owner-1', 15));
        self::assertSame('owner-1', $store->ownerOf('job:alpha'));
        self::assertFalse($store->acquire('job:alpha', 'owner-2', 15));

        $clock->advance(14);
        self::assertSame('owner-1', $store->ownerOf('job:alpha'));
        self::assertFalse($store->acquire('job:alpha', 'owner-2', 15));

        $clock->advance(1);
        self::assertNull($store->ownerOf('job:alpha'));
        self::assertTrue($store->acquire('job:alpha', 'owner-2', 20));
        self::assertSame('owner-2', $store->ownerOf('job:alpha'));
    }

    public function testRefreshExtendsExpiryAndRejectsWrongOwnerOrExpiredLock(): void
    {
        $clock = new FakeClock(500);
        $store = new InMemoryLockStore($clock);

        self::assertTrue($store->acquire('job:beta', 'owner-1', 10));
        self::assertFalse($store->refresh('job:beta', 'owner-2', 20));

        $clock->advance(6);
        self::assertTrue($store->refresh('job:beta', 'owner-1', 20));

        $clock->advance(19);
        self::assertSame('owner-1', $store->ownerOf('job:beta'));

        $clock->advance(1);
        self::assertNull($store->ownerOf('job:beta'));
        self::assertFalse($store->refresh('job:beta', 'owner-1', 20));
    }

    public function testReleaseAndForceRelease(): void
    {
        $clock = new FakeClock(10);
        $store = new InMemoryLockStore($clock);

        self::assertTrue($store->acquire('job:gamma', 'owner-1', 30));
        self::assertFalse($store->release('job:gamma', 'owner-2'));
        self::assertTrue($store->release('job:gamma', 'owner-1'));
        self::assertNull($store->ownerOf('job:gamma'));

        self::assertTrue($store->acquire('job:gamma', 'owner-2', 30));
        $store->forceRelease('job:gamma');
        self::assertNull($store->ownerOf('job:gamma'));
    }
}
