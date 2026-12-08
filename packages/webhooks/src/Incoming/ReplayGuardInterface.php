<?php
declare(strict_types=1);

namespace NeoFramework\Webhooks\Incoming;

interface ReplayGuardInterface
{
    public function claim(string $deliveryId, int $ttlSeconds = 3600): bool;
}
