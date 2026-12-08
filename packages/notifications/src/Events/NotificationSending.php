<?php
declare(strict_types=1);

namespace NeoFramework\Notifications\Events;

use NeoFramework\Notifications\Contracts\NotifiableInterface;
use NeoFramework\Notifications\Contracts\NotificationInterface;

/** Disparado imediatamente antes da entrega de uma notificação por um canal. */
final readonly class NotificationSending
{
    public function __construct(
        public NotifiableInterface $notifiable,
        public NotificationInterface $notification,
        public string $channel,
    ) {
    }
}
