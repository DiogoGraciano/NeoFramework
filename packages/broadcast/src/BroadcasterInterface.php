<?php
declare(strict_types=1);

namespace NeoFramework\Broadcast;

/** Contrato comum de publicação de mensagens em tempo real. */
interface BroadcasterInterface
{
    public function publish(BroadcastMessage $message): void;
}
