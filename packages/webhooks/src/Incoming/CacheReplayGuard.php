<?php
declare(strict_types=1);

namespace NeoFramework\Webhooks\Incoming;

use InvalidArgumentException;
use Psr\Cache\CacheItemPoolInterface;

final readonly class CacheReplayGuard implements ReplayGuardInterface
{
    public function __construct(
        private CacheItemPoolInterface $pool,
        private string $prefix = 'neoframework_webhook_replay_',
    ) {
        if ($this->prefix === '' || strpbrk($this->prefix, '{}()/\\@:') !== false) {
            throw new InvalidArgumentException('Replay guard cache prefix contains characters reserved by PSR-6.');
        }
    }

    public function claim(string $deliveryId, int $ttlSeconds = 3600): bool
    {
        if ($deliveryId === '') {
            throw new InvalidArgumentException('Delivery ID cannot be empty.');
        }

        if ($ttlSeconds < 1) {
            throw new InvalidArgumentException('Replay guard TTL must be at least 1 second.');
        }

        $item = $this->pool->getItem($this->prefix . hash('sha256', $deliveryId));
        if ($item->isHit()) {
            return false;
        }

        $item->set(true)->expiresAfter($ttlSeconds);
        $this->pool->save($item);

        return true;
    }
}
