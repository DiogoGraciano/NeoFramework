<?php
declare(strict_types=1);

namespace NeoFramework\Broadcast\Transports;

use InvalidArgumentException;
use NeoFramework\Broadcast\BroadcastException;
use NeoFramework\Broadcast\PubSubTransportInterface;
use Redis as PhpRedis;
use RedisException;

/**
 * Transporte pub/sub sobre `ext-redis` (`\Redis`).
 */
final readonly class PhpRedisPubSubTransport implements PubSubTransportInterface
{
    public function __construct(
        private PhpRedis $redis,
        private string $prefix = '',
        private int $pollTimeoutSeconds = 1,
    ) {
        if (!extension_loaded('redis')) {
            throw new BroadcastException('The redis extension is required by PhpRedisPubSubTransport.');
        }

        if ($pollTimeoutSeconds < 1) {
            throw new InvalidArgumentException('Poll timeout must be at least 1 second.');
        }
    }

    /**
     * @param array{host?:string,port?:int,password?:string,timeout?:float,database?:int,prefix?:string,poll_timeout?:int} $config
     */
    public static function fromConfig(array $config = []): self
    {
        if (!extension_loaded('redis')) {
            throw new BroadcastException('The redis extension is required by PhpRedisPubSubTransport.');
        }

        $host = (string) ($config['host'] ?? '127.0.0.1');
        if ($host === '') {
            throw new InvalidArgumentException('Redis host cannot be empty.');
        }

        $port = (int) ($config['port'] ?? 6379);
        $password = (string) ($config['password'] ?? '');
        $timeout = (float) ($config['timeout'] ?? 1.5);
        $database = isset($config['database']) ? (int) $config['database'] : null;
        $prefix = (string) ($config['prefix'] ?? '');
        $pollTimeout = (int) ($config['poll_timeout'] ?? 1);

        $redis = new PhpRedis();

        try {
            if (!$redis->connect($host, $port, $timeout)) {
                throw new BroadcastException("Failed to connect to Redis at {$host}:{$port}.");
            }
            if ($password !== '' && !$redis->auth($password)) {
                throw new BroadcastException('Failed to authenticate with Redis.');
            }
            if ($database !== null && !$redis->select($database)) {
                throw new BroadcastException("Failed to select Redis database {$database}.");
            }
        } catch (RedisException $e) {
            throw new BroadcastException('Failed to connect to Redis pub/sub transport: ' . $e->getMessage(), 0, $e);
        }

        return new self($redis, $prefix, $pollTimeout);
    }

    public function publish(string $channel, string $payload): void
    {
        if ($channel === '') {
            throw new InvalidArgumentException('Pub/sub channel cannot be empty.');
        }

        try {
            $this->redis->publish($this->prefixed($channel), $payload);
            $this->assertNoLastError('publish');
        } catch (RedisException $e) {
            throw new BroadcastException('Redis pub/sub publish failed: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * @param list<string>                    $channels
     * @param callable(string, string): mixed $onMessage
     */
    public function subscribe(array $channels, callable $onMessage): void
    {
        if ($channels === []) {
            return;
        }

        $prefixedChannels = array_values(array_map($this->prefixed(...), $channels));

        try {
            $this->redis->subscribe(
                $prefixedChannels,
                function (PhpRedis $redis, string $channel, string $payload) use ($onMessage, $prefixedChannels): void {
                    if ($onMessage($this->unprefixed($channel), $payload) === false) {
                        $redis->unsubscribe($prefixedChannels);
                    }
                },
            );
            $this->assertNoLastError('subscribe');
        } catch (RedisException $e) {
            throw new BroadcastException('Redis pub/sub subscribe failed: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * @param list<string> $channels
     * @return list<array{channel:string,payload:string}>
     */
    public function poll(array $channels, int $limit = 100): array
    {
        if ($channels === [] || $limit < 1) {
            return [];
        }

        $prefixedChannels = array_values(array_map($this->prefixed(...), $channels));
        $messages = [];
        $previousTimeout = $this->redis->getOption(PhpRedis::OPT_READ_TIMEOUT);

        try {
            $this->redis->setOption(PhpRedis::OPT_READ_TIMEOUT, $this->pollTimeoutSeconds);
            $this->redis->subscribe(
                $prefixedChannels,
                function (PhpRedis $redis, string $channel, string $payload) use (&$messages, $limit, $prefixedChannels): void {
                    $messages[] = [
                        'channel' => $this->unprefixed($channel),
                        'payload' => $payload,
                    ];

                    if (count($messages) >= $limit) {
                        $redis->unsubscribe($prefixedChannels);
                    }
                },
            );
        } catch (RedisException $e) {
            $message = strtolower($e->getMessage());
            if (!str_contains($message, 'read error') && !str_contains($message, 'timed out')) {
                throw new BroadcastException('Redis pub/sub poll failed: ' . $e->getMessage(), 0, $e);
            }
        } finally {
            $this->redis->setOption(PhpRedis::OPT_READ_TIMEOUT, $previousTimeout === false ? 0 : $previousTimeout);
        }

        return $messages;
    }

    private function prefixed(string $channel): string
    {
        return $this->prefix . $channel;
    }

    private function unprefixed(string $channel): string
    {
        if ($this->prefix !== '' && str_starts_with($channel, $this->prefix)) {
            return substr($channel, strlen($this->prefix));
        }

        return $channel;
    }

    private function assertNoLastError(string $operation): void
    {
        $error = $this->redis->getLastError();
        if ($error !== null) {
            $this->redis->clearLastError();
            throw new BroadcastException("Redis pub/sub {$operation} failed: {$error}");
        }
    }
}
