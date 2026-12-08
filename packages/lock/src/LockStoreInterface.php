<?php
declare(strict_types=1);

namespace NeoFramework\Lock;

/** Backend de persistência e coordenação atômica de locks. */
interface LockStoreInterface
{
    public function acquire(string $key, string $owner, int $ttlSeconds): bool;

    public function release(string $key, string $owner): bool;

    public function forceRelease(string $key): void;

    public function refresh(string $key, string $owner, int $ttlSeconds): bool;

    public function ownerOf(string $key): ?string;
}
