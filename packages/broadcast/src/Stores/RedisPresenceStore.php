<?php
declare(strict_types=1);

namespace NeoFramework\Broadcast\Stores;

use InvalidArgumentException;
use JsonException;
use NeoFramework\Broadcast\BroadcastException;
use NeoFramework\Broadcast\BroadcastMessage;
use NeoFramework\Broadcast\PresenceMember;
use NeoFramework\Broadcast\PresenceStoreInterface;
use NeoFramework\Core\RateLimit\ClockInterface;
use NeoFramework\Core\RateLimit\SystemClock;
use Redis as PhpRedis;
use RedisException;

/**
 * Store distribuído de presença sobre Redis usando um hash por canal e expiração por TTL.
 */
final readonly class RedisPresenceStore implements PresenceStoreInterface
{
    public function __construct(
        private PhpRedis $redis,
        private string $prefix = 'neoframework:presence:',
        private ClockInterface $clock = new SystemClock(),
    ) {
        if (!extension_loaded('redis')) {
            throw new BroadcastException('The redis extension is required by RedisPresenceStore.');
        }
    }

    /**
     * @param array{host?:string,port?:int,password?:string,timeout?:float,database?:int,prefix?:string} $config
     */
    public static function fromConfig(array $config = [], ?ClockInterface $clock = null): self
    {
        if (!extension_loaded('redis')) {
            throw new BroadcastException('The redis extension is required by RedisPresenceStore.');
        }

        $host = (string) ($config['host'] ?? '127.0.0.1');
        if ($host === '') {
            throw new InvalidArgumentException('Redis host cannot be empty.');
        }

        $port = (int) ($config['port'] ?? 6379);
        $password = (string) ($config['password'] ?? '');
        $timeout = (float) ($config['timeout'] ?? 1.5);
        $database = isset($config['database']) ? (int) $config['database'] : null;
        $prefix = (string) ($config['prefix'] ?? 'neoframework:presence:');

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
            throw new BroadcastException('Failed to connect to Redis presence store: ' . $e->getMessage(), 0, $e);
        }

        return new self($redis, $prefix, $clock ?? new SystemClock());
    }

    public function put(string $channel, PresenceMember $member, int $ttlSeconds): void
    {
        if ($channel === '') {
            throw new InvalidArgumentException('Presence channel cannot be empty.');
        }
        if ($ttlSeconds < 1) {
            throw new InvalidArgumentException('Presence TTL must be at least 1 second.');
        }

        $payload = BroadcastMessage::encodeJson([
            'id' => $member->id,
            'info' => $member->info,
            'joinedAt' => $member->joinedAt,
            'expiresAt' => $this->clock->now() + $ttlSeconds,
        ]);

        $key = $this->prefixed($channel);

        try {
            $this->redis->hSet($key, $member->id, $payload);
            $this->assertNoLastError('put');
            $this->redis->expire($key, $ttlSeconds);
            $this->assertNoLastError('expire');
        } catch (RedisException $e) {
            throw new BroadcastException('Redis presence put failed: ' . $e->getMessage(), 0, $e);
        }
    }

    public function remove(string $channel, string $memberId): void
    {
        if ($channel === '' || $memberId === '') {
            return;
        }

        try {
            $this->redis->hDel($this->prefixed($channel), $memberId);
            $this->assertNoLastError('remove');
        } catch (RedisException $e) {
            throw new BroadcastException('Redis presence remove failed: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * @return list<PresenceMember>
     */
    public function all(string $channel): array
    {
        if ($channel === '') {
            return [];
        }

        $key = $this->prefixed($channel);

        try {
            $entries = $this->redis->hGetAll($key);
            $this->assertNoLastError('all');
        } catch (RedisException $e) {
            throw new BroadcastException('Redis presence all failed: ' . $e->getMessage(), 0, $e);
        }

        if (!is_array($entries) || $entries === []) {
            return [];
        }

        $now = $this->clock->now();
        $members = [];
        /** @var list<string> $expiredIds */
        $expiredIds = [];

        foreach ($entries as $memberId => $raw) {
            $memberKey = (string) $memberId;
            if (!is_string($raw)) {
                $expiredIds[] = $memberKey;
                continue;
            }

            try {
                $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $expiredIds[] = $memberKey;
                continue;
            }

            if (!is_array($decoded)) {
                $expiredIds[] = $memberKey;
                continue;
            }

            $expiresAt = $decoded['expiresAt'] ?? 0;
            if ((is_int($expiresAt) ? $expiresAt : (int) $expiresAt) <= $now) {
                $expiredIds[] = $memberKey;
                continue;
            }

            $members[] = PresenceMember::fromArray($decoded);
        }

        if ($expiredIds !== []) {
            try {
                $this->redis->hDel($key, ...$expiredIds);
                $this->assertNoLastError('prune');
            } catch (RedisException $e) {
                throw new BroadcastException('Redis presence prune failed: ' . $e->getMessage(), 0, $e);
            }
        }

        return $members;
    }

    public function count(string $channel): int
    {
        return count($this->all($channel));
    }

    private function prefixed(string $channel): string
    {
        return $this->prefix . $channel;
    }

    private function assertNoLastError(string $operation): void
    {
        $error = $this->redis->getLastError();
        if ($error !== null) {
            $this->redis->clearLastError();
            throw new BroadcastException("Redis presence {$operation} failed: {$error}");
        }
    }
}
