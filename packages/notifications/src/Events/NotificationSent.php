<?php
declare(strict_types=1);

namespace NeoFramework\Notifications\Events;

use NeoFramework\Notifications\Contracts\NotifiableInterface;
use NeoFramework\Notifications\Contracts\NotificationInterface;

/** Disparado após a entrega bem-sucedida de uma notificação por um canal. */
final readonly class NotificationSent
{
    public function __construct(
        public NotifiableInterface $notifiable,
        public NotificationInterface $notification,
        public string $channel,
        public float $durationMs = 0.0,
    ) {
    }
}
