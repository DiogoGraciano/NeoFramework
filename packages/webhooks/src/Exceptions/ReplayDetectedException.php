<?php
declare(strict_types=1);

namespace NeoFramework\Webhooks\Exceptions;

use Throwable;

final class ReplayDetectedException extends WebhookException
{
    public function __construct(
        string $message = 'Duplicate webhook delivery detected.',
        int $code = 0,
        ?Throwable $previous = null,
        public readonly ?string $deliveryId = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
