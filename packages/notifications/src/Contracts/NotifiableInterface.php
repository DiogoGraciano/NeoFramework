<?php
declare(strict_types=1);

namespace NeoFramework\Notifications\Contracts;

/** Entidade capaz de receber notificações e informar rotas por canal. */
interface NotifiableInterface
{
    public function notifiableId(): string;

    public function routeNotificationFor(string $channel): mixed;
}
