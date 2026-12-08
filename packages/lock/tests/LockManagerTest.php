<?php
declare(strict_types=1);

namespace NeoFramework\Lock\Tests;

use InvalidArgumentException;
use NeoFramework\Core\RateLimit\ClockInterface;
use NeoFramework\Core\Testing\FakeClock;
use NeoFramework\Lock\Exceptions\LockAcquisitionException;
use NeoFramework\Lock\Lock;
use NeoFramework\Lock\LockManager;
use NeoFramework\Lock\LockStoreInterface;
use NeoFramework\Lock\Stores\InMemoryLockStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class LockManagerTest extends TestCase
{
    public function testAcquireAndContentionBetweenTwoOwners(): void
    {
        $manager = new LockManager(new InMemoryLockStore());

        $lockA = $manager->lock('billing:close', ttlSeconds: 30, owner: 'worker-a');
        $lockB = $manager->lock('billing:close', ttlSeconds: 30, owner: 'worker-b');

        self::assertSame('neoframework:lock:billing:close', $lockA->key());
        self::assertSame('worker-a', $lockA->owner());
        self::assertTrue($lockA->acquire());
        self::assertTrue($lockA->isOwnedByCurrentProcess());

        self::assertFalse($lockB->acquire());
        self::assertFalse($lockB->isOwnedByCurrentProcess());
    }

    public function testGeneratesUniqueCsprngOwnersWhenOmitted(): void
    {
        $manager = new LockManager(new InMemoryLockStore());

        $first = $manager->lock('job:a');
        $second = $manager->lock('job:a');

        self::assertNotSame('', $first->owner());
        self::assertSame(32, strlen($first->owner()));
        self::assertNotSame($first->owner(), $second->owner());
    }

    public function testReleaseOnlySucceedsForCurrentOwner(): void
    {
        $manager = new LockManager(new InMemoryLockStore());

        $lockA = $manager->lock('report:daily', owner: 'owner-a');
        $lockB = $manager->lock('report:daily', owner: 'owner-b');

        self::assertTrue($lockA->acquire());
        self::assertFalse($lockB->release());
        self::assertTrue($lockA->isOwnedByCurrentProcess());

        self::assertTrue($lockA->release());
        self::assertFalse($lockA->isOwnedByCurrentProcess());
        self::assertTrue($lockB->acquire());
    }

    public function testForceReleaseBreaksOwnershipRegardlessOfOwner(): void
    {
        $manager = new LockManager(new InMemoryLockStore());

        $lockA = $manager->lock('invoice:sync', owner: 'owner-a');
        $lockB = $manager->lock('invoice:sync', owner: 'owner-b');

        self::assertTrue($lockA->acquire());
        $lockB->forceRelease();

        self::assertFalse($lockA->isOwnedByCurrentProcess());
        self::assertTrue($lockB->acquire());
    }

    public function testRefreshExtendsLifetimeOnlyForCurrentOwner(): void
    {
        $clock = new FakeClock(100);
        $manager = new LockManager(new InMemoryLockStore($clock), clock: $clock);

        $lockA = $manager->lock('export:csv', ttlSeconds: 10, owner: 'owner-a');
        $lockB = $manager->lock('export:csv', ttlSeconds: 10, owner: 'owner-b');

        self::assertTrue($lockA->acquire());
        self::assertFalse($lockB->refresh(30));

        $clock->advance(5);
        self::assertTrue($lockA->refresh(20));

        // Original TTL (110) já passou, mas a renovação estendeu até 125.
        $clock->set(120);
        self::assertTrue($lockA->isOwnedByCurrentProcess());
        self::assertFalse($lockB->acquire());

        $clock->set(125);
        self::assertFalse($lockA->isOwnedByCurrentProcess());
        self::assertFalse($lockA->refresh(20));
        self::assertTrue($lockB->acquire());
    }

    public function testBlockSucceedsOnceLockBecomesAvailable(): void
    {
        $inner = new InMemoryLockStore();
        $inner->acquire('neoframework:lock:queued:job', 'holder', 30);

        $releasingStore = new class ($inner) implements LockStoreInterface {
            private int $attempts = 0;

            public function __construct(private readonly InMemoryLockStore $inner)
            {
            }

            public function acquire(string $key, string $owner, int $ttlSeconds): bool
            {
                $this->attempts++;
                if ($this->attempts === 3) {
                    $this->inner->release($key, 'holder');
                }

                return $this->inner->acquire($key, $owner, $ttlSeconds);
            }

            public function release(string $key, string $owner): bool
            {
                return $this->inner->release($key, $owner);
            }

            public function forceRelease(string $key): void
            {
                $this->inner->forceRelease($key);
            }

            public function refresh(string $key, string $owner, int $ttlSeconds): bool
            {
                return $this->inner->refresh($key, $owner, $ttlSeconds);
            }

            public function ownerOf(string $key): ?string
            {
                return $this->inner->ownerOf($key);
            }
        };

        $manager = new LockManager($releasingStore);
        $waiter = $manager->lock('queued:job', owner: 'waiter');

        self::assertTrue($waiter->block(waitSeconds: 2, sleepMs: 1));
        self::assertTrue($waiter->isOwnedByCurrentProcess());
    }

    public function testBlockReturnsFalseOnTimeout(): void
    {
        $advancingClock = new class implements ClockInterface {
            private int $now = 100;

            public function now(): int
            {
                return $this->now++;
            }
        };

        $store = new InMemoryLockStore();
        $store->acquire('neoframework:lock:contended', 'holder', 60);

        $waiter = new Lock($store, 'neoframework:lock:contended', 30, 'waiter', $advancingClock);

        self::assertFalse($waiter->block(waitSeconds: 2, sleepMs: 1));
        self::assertFalse($waiter->block(waitSeconds: 0, sleepMs: 1));
    }

    /** @return array<string, array{int, int}> */
    public static function invalidBlockArgumentsProvider(): array
    {
        return [
            'negative waitSeconds' => [-1, 50],
            'negative sleepMs' => [1, -1],
        ];
    }

    #[DataProvider('invalidBlockArgumentsProvider')]
    public function testBlockRejectsNegativeWaitOrSleep(int $waitSeconds, int $sleepMs): void
    {
        $lock = (new LockManager(new InMemoryLockStore()))->lock('invalid:block');

        $this->expectException(InvalidArgumentException::class);
        $lock->block($waitSeconds, $sleepMs);
    }

    public function testGetAcquiresExecutesAndReleasesLock(): void
    {
        $manager = new LockManager(new InMemoryLockStore());
        $lock = $manager->lock('critical:task', owner: 'runner');

        $result = $lock->get(function () use ($lock): string {
            self::assertTrue($lock->isOwnedByCurrentProcess());

            return 'done';
        });

        self::assertSame('done', $result);
        self::assertFalse($lock->isOwnedByCurrentProcess());
    }

    public function testGetReleasesLockWhenCallbackThrows(): void
    {
        $manager = new LockManager(new InMemoryLockStore());
        $lockA = $manager->lock('failing:task', owner: 'runner-a');
        $lockB = $manager->lock('failing:task', owner: 'runner-b');

        try {
            $lockA->get(static function (): never {
                throw new RuntimeException('boom');
            });
            self::fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }

        self::assertFalse($lockA->isOwnedByCurrentProcess());
        self::assertTrue($lockB->acquire());
    }

    public function testGetThrowsLockAcquisitionExceptionWhenContended(): void
    {
        $manager = new LockManager(new InMemoryLockStore());
        $holder = $manager->lock('busy:task', owner: 'holder');
        $contender = $manager->lock('busy:task', owner: 'contender');

        self::assertTrue($holder->acquire());

        $executed = false;
        try {
            $contender->get(static function () use (&$executed): void {
                $executed = true;
            });
            self::fail('Expected LockAcquisitionException was not thrown.');
        } catch (LockAcquisitionException $e) {
            self::assertStringContainsString('busy:task', $e->getMessage());
        }

        self::assertFalse($executed);
    }

    public function testWithoutOverlappingCoordinatesExecutionAndReleases(): void
    {
        $manager = new LockManager(new InMemoryLockStore());

        $output = $manager->withoutOverlapping('cron:reconcile', static fn (): int => 42, ttlSeconds: 60);
        self::assertSame(42, $output);

        $holder = $manager->lock('cron:reconcile', owner: 'other');
        self::assertTrue($holder->acquire());

        $this->expectException(LockAcquisitionException::class);
        $manager->withoutOverlapping('cron:reconcile', static fn (): int => 99);
    }

    public function testRejectsEmptyKeyOrNonPositiveTtl(): void
    {
        $manager = new LockManager(new InMemoryLockStore());

        $this->expectException(InvalidArgumentException::class);
        $manager->lock('');
    }

    public function testLockRejectsNonPositiveTtlAndEmptyOwner(): void
    {
        $store = new InMemoryLockStore();

        try {
            new Lock($store, 'valid', 0);
            self::fail('Expected InvalidArgumentException for zero TTL.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        new Lock($store, 'valid', 10, '');
    }
}
