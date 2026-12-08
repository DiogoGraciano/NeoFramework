<?php
declare(strict_types=1);

namespace NeoFramework\Broadcast;

/** Armazenamento de membros ativos em canais de presença com suporte a TTL. */
interface PresenceStoreInterface
{
    public function put(string $channel, PresenceMember $member, int $ttlSeconds): void;

    public function remove(string $channel, string $memberId): void;

    /**
     * @return list<PresenceMember>
     */
    public function all(string $channel): array;

    public function count(string $channel): int;
}
