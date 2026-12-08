<?php
declare(strict_types=1);

namespace NeoFramework\Broadcast;

/** Broadcaster no-op para desativar entregas em ambientes locais ou testes simples. */
final class NullBroadcaster implements BroadcasterInterface
{
    public function publish(BroadcastMessage $message): void
    {
    }
}
