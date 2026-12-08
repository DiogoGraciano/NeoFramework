<?php
declare(strict_types=1);

namespace NeoFramework\Webhooks\Events;

use NeoFramework\Webhooks\Incoming\IncomingWebhook;

final readonly class WebhookReceived
{
    public function __construct(
        public IncomingWebhook $webhook,
    ) {
    }
}
