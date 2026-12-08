<?php
declare(strict_types=1);

namespace NeoFramework\Notifications\Contracts;

/** Marca uma notificação para despacho assíncrono em fila. */
interface ShouldQueueInterface extends NotificationInterface
{
    public function queueName(): string;

    public function delaySeconds(): ?int;

    /**
     * @return array<string,mixed>
     */
    public function toQueuePayload(): array;
}
