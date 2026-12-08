<?php
declare(strict_types=1);

namespace NeoFramework\Lock\Tests;

use NeoFramework\Core\Testing\FakeClock;
use NeoFramework\Lock\Stores\FlockLockStore;
use PHPUnit\Framework\TestCase;

final class FlockLockStoreTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'neoframework-flock-' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->directory)) {
            return;
        }

        $files = glob($this->directory . DIRECTORY_SEPARATOR . '*');
        if (is_array($files)) {
            foreach ($files as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }
        @rmdir($this->directory);
    }

    public function testSanitizesPathTraversalKeysInsideLockDirectory(): void
    {
        $clock = new FakeClock(1_000);
        $store = new FlockLockStore($this->directory, $clock);

        self::assertTrue($store->acquire('../../etc/passwd', 'owner-1', 30));
        self::assertTrue($store->acquire('a/b', 'owner-2', 30));
        self::assertTrue($store->acquire('a:b', 'owner-3', 30));

        self::assertSame('owner-1', $store->ownerOf('../../etc/passwd'));
        self::assertSame('owner-2', $store->ownerOf('a/b'));
        self::assertSame('owner-3', $store->ownerOf('a:b'));

        $files = glob($this->directory . DIRECTORY_SEPARATOR . '*.lock');
        self::assertIsArray($files);
        self::assertCount(3, $files);

        $realDir = realpath($this->directory);
        self::assertIsString($realDir);
        foreach ($files as $file) {
            self::assertSame($realDir, dirname((string) realpath($file)));
        }
    }

    public function testContentionExpirationRefreshAndRelease(): void
    {
        $clock = new FakeClock(2_000);
        $store = new FlockLockStore($this->directory, $clock);

        self::assertTrue($store->acquire('order:100', 'worker-a', 10));
        self::assertFalse($store->acquire('order:100', 'worker-b', 10));
        self::assertSame('worker-a', $store->ownerOf('order:100'));

        self::assertFalse($store->release('order:100', 'worker-b'));
        self::assertFalse($store->refresh('order:100', 'worker-b', 20));

        $clock->advance(5);
        self::assertTrue($store->refresh('order:100', 'worker-a', 20));

        $clock->advance(19);
        self::assertSame('worker-a', $store->ownerOf('order:100'));

        $clock->advance(1);
        self::assertNull($store->ownerOf('order:100'));
        self::assertTrue($store->acquire('order:100', 'worker-b', 10));

        self::assertTrue($store->release('order:100', 'worker-b'));
        self::assertNull($store->ownerOf('order:100'));
    }

    public function testForceReleaseRemovesActiveLock(): void
    {
        $clock = new FakeClock(3_000);
        $store = new FlockLockStore($this->directory, $clock);

        self::assertTrue($store->acquire('sync:catalog', 'worker-a', 60));
        $store->forceRelease('sync:catalog');

        self::assertNull($store->ownerOf('sync:catalog'));
        self::assertTrue($store->acquire('sync:catalog', 'worker-b', 60));
    }
}
