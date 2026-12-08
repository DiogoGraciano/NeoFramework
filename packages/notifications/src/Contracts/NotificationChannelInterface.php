<?php
declare(strict_types=1);

namespace NeoFramework\Notifications\Contracts;

/** Contrato de canal responsável pela entrega efetiva de uma notificação. */
interface NotificationChannelInterface
{
    public function send(NotifiableInterface $notifiable, NotificationInterface $notification): void;
}
