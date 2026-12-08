<?php
declare(strict_types=1);

namespace NeoFramework\Webhooks\Incoming;

use InvalidArgumentException;
use NeoFramework\Core\RateLimit\ClockInterface;
use NeoFramework\Core\RateLimit\SystemClock;

final class InMemoryReplayGuard implements ReplayGuardInterface
{
    /** @var array<string, int> */
    private array $claimed = [];

    public function __construct(
        private readonly ClockInterface $clock = new SystemClock(),
    ) {
    }

    public function claim(string $deliveryId, int $ttlSeconds = 3600): bool
    {
        if ($deliveryId === '') {
            throw new InvalidArgumentException('Delivery ID cannot be empty.');
        }

        if ($ttlSeconds < 1) {
            throw new InvalidArgumentException('Replay guard TTL must be at least 1 second.');
        }

        $now = $this->clock->now();
        $this->pruneExpired($now);

        if (isset($this->claimed[$deliveryId])) {
            return false;
        }

        $this->claimed[$deliveryId] = $now + $ttlSeconds;

        return true;
    }

    public function clear(): void
    {
        $this->claimed = [];
    }

    private function pruneExpired(int $now): void
    {
        foreach ($this->claimed as $id => $expiresAt) {
            if ($expiresAt <= $now) {
                unset($this->claimed[$id]);
            }
        }
    }
}
