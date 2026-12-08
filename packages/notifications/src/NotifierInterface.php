<?php
declare(strict_types=1);

namespace NeoFramework\Notifications;

use NeoFramework\Notifications\Contracts\NotifiableInterface;
use NeoFramework\Notifications\Contracts\NotificationInterface;

/** Contrato principal para envio imediato ou enfileirado de notificações. */
interface NotifierInterface
{
    public function send(NotifiableInterface $notifiable, NotificationInterface $notification): void;

    /**
     * @param list<string>|null $channels
     */
    public function sendNow(NotifiableInterface $notifiable, NotificationInterface $notification, ?array $channels = null): void;
}
