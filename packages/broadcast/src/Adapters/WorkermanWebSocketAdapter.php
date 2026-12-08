<?php
declare(strict_types=1);

namespace NeoFramework\Broadcast\Adapters;

use NeoFramework\Broadcast\BroadcastException;
use NeoFramework\Broadcast\WebSocketServerInterface;

/**
 * Adapter dinâmico para `Workerman\Worker` / `Workerman\Connection\TcpConnection`.
 *
 * Interage com conexões via `object` e `method_exists()` para não exigir
 * `workerman/workerman` instalado em ambientes de teste ou análise estática.
 */
final class WorkermanWebSocketAdapter implements WebSocketServerInterface
{
    /** @var array<string, object> */
    private array $connections = [];

    public function __construct(private readonly ?object $worker = null)
    {
    }

    public static function isAvailable(): bool
    {
        return class_exists('Workerman\\Worker');
    }

    public static function createWorker(string $listen = 'websocket://0.0.0.0:2346'): object
    {
        $workerClass = 'Workerman\\Worker';
        if (!class_exists($workerClass)) {
            throw new BroadcastException('O pacote workerman/workerman não está instalado.');
        }

        return new $workerClass($listen);
    }

    public function registerConnection(object $connection, string|int|null $connectionId = null): string|int
    {
        $id = $connectionId;
        if ($id === null) {
            $nativeId = $connection->id ?? null;
            $id = is_int($nativeId) || is_string($nativeId) ? $nativeId : spl_object_id($connection);
        }

        $this->connections[(string) $id] = $connection;

        return $id;
    }

    public function unregisterConnection(string|int $connectionId): void
    {
        unset($this->connections[(string) $connectionId]);
    }

    public function push(string|int $connectionId, string $payload): bool
    {
        $connection = $this->resolveConnection($connectionId);
        if ($connection === null || !method_exists($connection, 'send')) {
            return false;
        }

        return $connection->send($payload) !== false;
    }

    public function close(string|int $connectionId): void
    {
        $connection = $this->resolveConnection($connectionId);
        if ($connection !== null && method_exists($connection, 'close')) {
            $connection->close();
        }

        unset($this->connections[(string) $connectionId]);
    }

    public function hasConnection(string|int $connectionId): bool
    {
        return $this->resolveConnection($connectionId) !== null;
    }

    private function resolveConnection(string|int $connectionId): ?object
    {
        $key = (string) $connectionId;
        if (isset($this->connections[$key])) {
            return $this->connections[$key];
        }

        if ($this->worker !== null) {
            $workerConnections = $this->worker->connections ?? null;
            if (is_array($workerConnections)) {
                $candidate = $workerConnections[$connectionId] ?? $workerConnections[$key] ?? null;
                if (is_object($candidate)) {
                    return $candidate;
                }
            }
        }

        return null;
    }
}
