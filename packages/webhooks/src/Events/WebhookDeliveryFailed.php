<?php
declare(strict_types=1);

namespace NeoFramework\Webhooks\Events;

use NeoFramework\Webhooks\Outgoing\WebhookDelivery;
use NeoFramework\Webhooks\Outgoing\WebhookSubscription;

final readonly class WebhookDeliveryFailed
{
    public function __construct(
        public WebhookSubscription $subscription,
        public WebhookDelivery $delivery,
    ) {
    }
}
