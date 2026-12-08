<?php
declare(strict_types=1);

namespace NeoFramework\Notifications\Contracts;

/** Contrato base de uma notificação e seus canais de entrega. */
interface NotificationInterface
{
    /**
     * @return list<string>
     */
    public function via(NotifiableInterface $notifiable): array;
}
