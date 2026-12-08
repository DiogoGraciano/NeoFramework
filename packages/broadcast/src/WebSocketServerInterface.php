<?php
declare(strict_types=1);

namespace NeoFramework\Broadcast;

/** Contrato de transporte para entrega de frames em conexões WebSocket ativas. */
interface WebSocketServerInterface
{
    public function push(string|int $connectionId, string $payload): bool;

    public function close(string|int $connectionId): void;

    public function hasConnection(string|int $connectionId): bool;
}
