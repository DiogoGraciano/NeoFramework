<?php
declare(strict_types=1);

namespace NeoFramework\Webhooks\Outgoing;

final readonly class WebhookDelivery
{
    public function __construct(
        public string $id,
        public string $subscriptionId,
        public string $event,
        public string $url,
        public int $attempt,
        public ?int $statusCode,
        public ?string $responseBody,
        public bool $succeeded,
        public ?string $error,
        public int $deliveredAt,
    ) {
    }
}
