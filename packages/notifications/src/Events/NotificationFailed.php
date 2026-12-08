<?php
declare(strict_types=1);

namespace NeoFramework\Notifications\Events;

use NeoFramework\Notifications\Contracts\NotifiableInterface;
use NeoFramework\Notifications\Contracts\NotificationInterface;
use Throwable;

/** Disparado quando um canal falha ao entregar uma notificação. */
final readonly class NotificationFailed
{
    public function __construct(
        public NotifiableInterface $notifiable,
        public NotificationInterface $notification,
        public string $channel,
        public Throwable $exception,
        public float $durationMs = 0.0,
    ) {
    }
}
