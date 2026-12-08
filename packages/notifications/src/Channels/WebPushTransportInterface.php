<?php
declare(strict_types=1);

namespace NeoFramework\Notifications\Channels;

use NeoFramework\Notifications\Messages\WebPushMessage;

/** Contrato de transporte para envio de notificações Web Push. */
interface WebPushTransportInterface
{
    /**
     * @param string|array<string,mixed> $subscription
     */
    public function send(string|array $subscription, WebPushMessage $message): void;
}
