<?php
declare(strict_types=1);

namespace NeoFramework\Lock\Stores;

use InvalidArgumentException;
use NeoFramework\Core\RateLimit\ClockInterface;
use NeoFramework\Core\RateLimit\SystemClock;
use NeoFramework\Lock\LockStoreInterface;

/** Store em memória com expiração determinística via ClockInterface. */
final class InMemoryLockStore implements LockStoreInterface
{
    /** @var array<string, array{owner: string, expiresAt: int}> */
    private array $locks = [];

    public function __construct(private readonly ClockInterface $clock = new SystemClock())
    {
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

        $this->purgeIfExpired($key);
        if (isset($this->locks[$key])) {
            return false;
        }

        $this->locks[$key] = [
            'owner' => $owner,
            'expiresAt' => $this->clock->now() + $ttlSeconds,
        ];

        return true;
    }

    public function release(string $key, string $owner): bool
    {
        if ($key === '' || $owner === '') {
            return false;
        }

        $this->purgeIfExpired($key);
        if (!isset($this->locks[$key]) || $this->locks[$key]['owner'] !== $owner) {
            return false;
        }

        unset($this->locks[$key]);

        return true;
    }

    public function forceRelease(string $key): void
    {
        if ($key === '') {
            return;
        }

        unset($this->locks[$key]);
    }

    public function refresh(string $key, string $owner, int $ttlSeconds): bool
    {
        if ($ttlSeconds < 1) {
            throw new InvalidArgumentException('Lock TTL must be at least 1 second.');
        }
        if ($key === '' || $owner === '') {
            return false;
        }

        $this->purgeIfExpired($key);
        if (!isset($this->locks[$key]) || $this->locks[$key]['owner'] !== $owner) {
            return false;
        }

        $this->locks[$key]['expiresAt'] = $this->clock->now() + $ttlSeconds;

        return true;
    }

    public function ownerOf(string $key): ?string
    {
        if ($key === '') {
            return null;
        }

        $this->purgeIfExpired($key);

        return $this->locks[$key]['owner'] ?? null;
    }

    public function clear(): void
    {
        $this->locks = [];
    }

    private function purgeIfExpired(string $key): void
    {
        if (isset($this->locks[$key]) && $this->locks[$key]['expiresAt'] <= $this->clock->now()) {
            unset($this->locks[$key]);
        }
    }
}
