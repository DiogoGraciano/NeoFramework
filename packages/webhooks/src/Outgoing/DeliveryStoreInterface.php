<?php
declare(strict_types=1);

namespace NeoFramework\Webhooks\Outgoing;

interface DeliveryStoreInterface
{
    public function record(WebhookDelivery $delivery): void;

    /**
     * @return list<WebhookDelivery>
     */
    public function forSubscription(string $subscriptionId, int $limit = 50): array;
}
