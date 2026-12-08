<?php
declare(strict_types=1);

namespace NeoFramework\Webhooks\Outgoing;

use InvalidArgumentException;

final class InMemoryDeliveryStore implements DeliveryStoreInterface
{
    /** @var list<WebhookDelivery> */
    private array $deliveries = [];

    public function record(WebhookDelivery $delivery): void
    {
        $this->deliveries[] = $delivery;
    }

    /**
     * @return list<WebhookDelivery>
     */
    public function forSubscription(string $subscriptionId, int $limit = 50): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Limit must be at least 1.');
        }

        $matching = array_values(array_filter(
            array_reverse($this->deliveries),
            static fn (WebhookDelivery $delivery): bool => $delivery->subscriptionId === $subscriptionId,
        ));

        return array_slice($matching, 0, $limit);
    }

    /**
     * @return list<WebhookDelivery>
     */
    public function all(): array
    {
        return array_reverse($this->deliveries);
    }
}
