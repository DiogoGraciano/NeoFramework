<?php
declare(strict_types=1);

namespace NeoFramework\Broadcast;

use InvalidArgumentException;
use NeoFramework\Broadcast\Stores\InMemoryPresenceStore;
use NeoFramework\Core\Auth\IdentityInterface;
use NeoFramework\Core\RateLimit\ClockInterface;
use NeoFramework\Core\RateLimit\SystemClock;

/** Registro de presença de identidades conectadas por canal. */
final class PresenceRegistry
{
    public function __construct(
        private readonly PresenceStoreInterface $store = new InMemoryPresenceStore(),
        private readonly ClockInterface $clock = new SystemClock(),
        private readonly int $ttlSeconds = 300,
    ) {
        if ($ttlSeconds < 1) {
            throw new InvalidArgumentException('Presence TTL must be at least 1 second.');
        }
    }

    /**
     * @param array<string, mixed> $info
     */
    public function join(
        string $channel,
        IdentityInterface $identity,
        array $info = [],
        ?int $ttlSeconds = null,
    ): PresenceMember {
        if ($channel === '') {
            throw new InvalidArgumentException('Presence channel cannot be empty.');
        }

        $ttl = $ttlSeconds ?? $this->ttlSeconds;
        if ($ttl < 1) {
            throw new InvalidArgumentException('Presence TTL must be at least 1 second.');
        }

        $member = new PresenceMember(
            id: $identity->id(),
            info: $info,
            joinedAt: $this->clock->now(),
        );

        $this->store->put($channel, $member, $ttl);

        return $member;
    }

    public function leave(string $channel, IdentityInterface|string $member): void
    {
        $memberId = $member instanceof IdentityInterface ? $member->id() : $member;
        if ($channel === '' || $memberId === '') {
            return;
        }

        $this->store->remove($channel, $memberId);
    }

    /**
     * @return list<PresenceMember>
     */
    public function members(string $channel): array
    {
        return $this->store->all($channel);
    }

    public function count(string $channel): int
    {
        return $this->store->count($channel);
    }

    public function store(): PresenceStoreInterface
    {
        return $this->store;
    }
}
