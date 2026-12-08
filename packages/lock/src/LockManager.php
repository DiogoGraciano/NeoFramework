<?php
declare(strict_types=1);

namespace NeoFramework\Lock;

use InvalidArgumentException;
use NeoFramework\Core\RateLimit\ClockInterface;
use NeoFramework\Core\RateLimit\SystemClock;

/** Gerenciador de locks com prefixo de namespace configurável. */
final readonly class LockManager implements LockFactoryInterface
{
    public function __construct(
        private LockStoreInterface $store,
        private string $prefix = 'neoframework:lock:',
        private ClockInterface $clock = new SystemClock(),
    ) {
    }

    public function lock(string $name, int $ttlSeconds = 30, ?string $owner = null): LockInterface
    {
        if ($name === '') {
            throw new InvalidArgumentException('Lock name cannot be empty.');
        }

        return new Lock(
            $this->store,
            $this->prefix . $name,
            $ttlSeconds,
            $owner,
            $this->clock,
        );
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function withoutOverlapping(string $name, callable $callback, int $ttlSeconds = 60): mixed
    {
        return $this->lock($name, $ttlSeconds)->get($callback);
    }
}
