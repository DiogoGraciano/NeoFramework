<?php
declare(strict_types=1);

namespace NeoFramework\Broadcast\Adapters;

use InvalidArgumentException;
use NeoFramework\Broadcast\BroadcastException;
use NeoFramework\Broadcast\WebSocketServerInterface;

/**
 * Adapter dinâmico para `Swoole\WebSocket\Server`.
 *
 * Interage com o servidor via `object` e `method_exists()` para não exigir
 * `ext-swoole` em ambientes sem a extensão (como análise estática e testes unitários).
 */
final readonly class SwooleWebSocketAdapter implements WebSocketServerInterface
{
    public function __construct(private object $server)
    {
        if (!method_exists($server, 'push')) {
            throw new InvalidArgumentException('Swoole WebSocket server object must expose a push() method.');
        }
    }

    public static function isAvailable(): bool
    {
        return extension_loaded('swoole') && class_exists('Swoole\\WebSocket\\Server');
    }

    public static function createServer(string $host = '0.0.0.0', int $port = 9501): object
    {
        $serverClass = 'Swoole\\WebSocket\\Server';
        if (!extension_loaded('swoole') || !class_exists($serverClass)) {
            throw new BroadcastException('A extensão ext-swoole não está carregada.');
        }

        return new $serverClass($host, $port);
    }

    public function push(string|int $connectionId, string $payload): bool
    {
        $fd = self::normalizeFd($connectionId);
        if ($fd === null || !$this->hasConnection($fd)) {
            return false;
        }

        return $this->server->push($fd, $payload) !== false;
    }

    public function close(string|int $connectionId): void
    {
        $fd = self::normalizeFd($connectionId);
        if ($fd === null) {
            return;
        }

        if (method_exists($this->server, 'disconnect')) {
            $this->server->disconnect($fd);

            return;
        }

        if (method_exists($this->server, 'close')) {
            $this->server->close($fd);
        }
    }

    public function hasConnection(string|int $connectionId): bool
    {
        $fd = self::normalizeFd($connectionId);
        if ($fd === null) {
            return false;
        }

        if (method_exists($this->server, 'isEstablished')) {
            return (bool) $this->server->isEstablished($fd);
        }

        if (method_exists($this->server, 'exist')) {
            return (bool) $this->server->exist($fd);
        }

        return true;
    }

    private static function normalizeFd(string|int $connectionId): ?int
    {
        if (is_int($connectionId)) {
            return $connectionId > 0 ? $connectionId : null;
        }

        if ($connectionId === '' || !ctype_digit($connectionId)) {
            return null;
        }

        $fd = (int) $connectionId;

        return $fd > 0 ? $fd : null;
    }
}
