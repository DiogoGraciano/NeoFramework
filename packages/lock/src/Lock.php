<?php
declare(strict_types=1);

namespace NeoFramework\Lock;

use InvalidArgumentException;
use NeoFramework\Core\RateLimit\ClockInterface;
use NeoFramework\Core\RateLimit\SystemClock;
use NeoFramework\Lock\Exceptions\LockAcquisitionException;

/** Implementação padrão de LockInterface apoiada em um LockStoreInterface. */
final readonly class Lock implements LockInterface
{
    private string $owner;

    public function __construct(
        private LockStoreInterface $store,
        private string $key,
        private int $ttlSeconds = 30,
        ?string $owner = null,
        private ClockInterface $clock = new SystemClock(),
    ) {
        if ($this->key === '') {
            throw new InvalidArgumentException('Lock key cannot be empty.');
        }
        if ($this->ttlSeconds < 1) {
            throw new InvalidArgumentException('Lock TTL must be at least 1 second.');
        }
        if ($owner === '') {
            throw new InvalidArgumentException('Lock owner cannot be empty.');
        }

        $this->owner = $owner ?? bin2hex(random_bytes(16));
    }

    public function acquire(): bool
    {
        return $this->store->acquire($this->key, $this->owner, $this->ttlSeconds);
    }

    public function block(int $waitSeconds, int $sleepMs = 50): bool
    {
        if ($waitSeconds < 0) {
            throw new InvalidArgumentException('Wait seconds cannot be negative.');
        }
        if ($sleepMs < 0) {
            throw new InvalidArgumentException('Sleep milliseconds cannot be negative.');
        }

        if ($waitSeconds === 0) {
            return $this->acquire();
        }

        $sleepUs = $sleepMs * 1000;
        $clockDeadline = $this->clock->now() + $waitSeconds;
        $monoDeadlineNs = hrtime(true) + ($waitSeconds * 1_000_000_000);
        // SystemClock tem precisão de 1 segundo inteiro (time()): usar hrtime evita
        // abortar antes do prazo quando a chamada cruza a virada do segundo.
        $useClockDeadline = !$this->clock instanceof SystemClock;

        while (true) {
            if ($this->acquire()) {
                return true;
            }

            $remainingNs = $monoDeadlineNs - hrtime(true);
            if ($remainingNs <= 0 || ($useClockDeadline && $this->clock->now() >= $clockDeadline)) {
                return false;
            }

            if ($sleepUs > 0) {
                $stepUs = min($sleepUs, max(1, (int) intdiv($remainingNs, 1000)));
                usleep($stepUs);
            }
        }
    }

    public function release(): bool
    {
        return $this->store->release($this->key, $this->owner);
    }

    public function forceRelease(): void
    {
        $this->store->forceRelease($this->key);
    }

    public function refresh(int $ttlSeconds): bool
    {
        if ($ttlSeconds < 1) {
            throw new InvalidArgumentException('Lock TTL must be at least 1 second.');
        }

        return $this->store->refresh($this->key, $this->owner, $ttlSeconds);
    }

    public function isOwnedByCurrentProcess(): bool
    {
        return $this->store->ownerOf($this->key) === $this->owner;
    }

    public function owner(): string
    {
        return $this->owner;
    }

    public function key(): string
    {
        return $this->key;
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     *
     * @throws LockAcquisitionException
     */
    public function get(callable $callback): mixed
    {
        if (!$this->acquire()) {
            throw LockAcquisitionException::forKey($this->key);
        }

        try {
            return $callback();
        } finally {
            $this->release();
        }
    }
}
