<?php
declare(strict_types=1);

namespace NeoFramework\Broadcast\Stores;

use InvalidArgumentException;
use NeoFramework\Broadcast\PresenceMember;
use NeoFramework\Broadcast\PresenceStoreInterface;
use NeoFramework\Core\RateLimit\ClockInterface;
use NeoFramework\Core\RateLimit\SystemClock;

/** Store em memória de membros de presença com expiração determinística via ClockInterface. */
final class InMemoryPresenceStore implements PresenceStoreInterface
{
    /** @var array<string, array<string, array{member:PresenceMember,expiresAt:int}>> */
    private array $channels = [];

    public function __construct(private readonly ClockInterface $clock = new SystemClock())
    {
    }

    public function put(string $channel, PresenceMember $member, int $ttlSeconds): void
    {
        if ($channel === '') {
            throw new InvalidArgumentException('Presence channel cannot be empty.');
        }
        if ($ttlSeconds < 1) {
            throw new InvalidArgumentException('Presence TTL must be at least 1 second.');
        }

        $this->purgeExpired($channel);
        $this->channels[$channel][$member->id] = [
            'member' => $member,
            'expiresAt' => $this->clock->now() + $ttlSeconds,
        ];
    }

    public function remove(string $channel, string $memberId): void
    {
        if ($channel === '' || $memberId === '') {
            return;
        }

        unset($this->channels[$channel][$memberId]);
        if (($this->channels[$channel] ?? []) === []) {
            unset($this->channels[$channel]);
        }
    }

    /**
     * @return list<PresenceMember>
     */
    public function all(string $channel): array
    {
        if ($channel === '') {
            return [];
        }

        $this->purgeExpired($channel);

        $members = [];
        foreach ($this->channels[$channel] ?? [] as $entry) {
            $members[] = $entry['member'];
        }

        return $members;
    }

    public function count(string $channel): int
    {
        return count($this->all($channel));
    }

    public function clear(): void
    {
        $this->channels = [];
    }

    private function purgeExpired(string $channel): void
    {
        if (!isset($this->channels[$channel])) {
            return;
        }

        $now = $this->clock->now();
        foreach ($this->channels[$channel] as $memberId => $entry) {
            if ($entry['expiresAt'] <= $now) {
                unset($this->channels[$channel][$memberId]);
            }
        }

        if ($this->channels[$channel] === []) {
            unset($this->channels[$channel]);
        }
    }
}
