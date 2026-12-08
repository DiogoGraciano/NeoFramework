<?php
declare(strict_types=1);

namespace NeoFramework\Webhooks\Outgoing;

interface WebhookDispatcherInterface
{
    /**
     * @param array<array-key, mixed> $payload
     */
    public function dispatch(WebhookSubscription $subscription, string $event, array $payload): WebhookDelivery;
}
