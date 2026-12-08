<?php
declare(strict_types=1);

namespace NeoFramework\Lock\Stores;

use InvalidArgumentException;
use NeoFramework\Lock\Exceptions\LockException;
use NeoFramework\Lock\LockStoreInterface;
use Redis as PhpRedis;
use RedisException;

/**
 * Store distribuído para Redis usando `SET ... NX EX` e scripts Lua atômicos.
 *
 * A verificação de propriedade e remoção/renovação acontecem dentro de Lua
 * para impedir que um worker libere ou estenda um lock cujo TTL expirou e já
 * foi assumido por outro processo.
 */
final readonly class RedisLockStore implements LockStoreInterface
{
    private const RELEASE_SCRIPT = <<<'LUA'
    if redis.call('GET', KEYS[1]) == ARGV[1] then
        return redis.call('DEL', KEYS[1])
    else
        return 0
    end
    LUA;

    private const REFRESH_SCRIPT = <<<'LUA'
    if redis.call('GET', KEYS[1]) == ARGV[1] then
        return redis.call('EXPIRE', KEYS[1], tonumber(ARGV[2]))
    else
        return 0
    end
    LUA;

    public function __construct(
        private PhpRedis $redis,
        private string $prefix = '',
    ) {
    }

    /**
     * @param array{host?:string,port?:int,password?:string,timeout?:float,database?:int,prefix?:string} $config
     */
    public static function fromConfig(array $config = []): self
    {
        if (!extension_loaded('redis')) {
            throw new LockException('The redis extension is required by RedisLockStore.');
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

        $redis = new PhpRedis();

        try {
            if (!$redis->connect($host, $port, $timeout)) {
                throw new LockException("Failed to connect to Redis at {$host}:{$port}.");
            }
            if ($password !== '' && !$redis->auth($password)) {
                throw new LockException('Failed to authenticate with Redis.');
            }
            if ($database !== null && !$redis->select($database)) {
                throw new LockException("Failed to select Redis database {$database}.");
            }
        } catch (RedisException $e) {
            throw new LockException('Failed to connect to Redis lock store: ' . $e->getMessage(), 0, $e);
        }

        return new self($redis, $prefix);
    }

    public function acquire(string $key, string $owner, int $ttlSeconds): bool
    {
        if ($key === '') {
            throw new InvalidArgumentException('Lock key cannot be empty.');
        }
        if ($owner === '') {
            throw new InvalidArgumentException('Lock owner cannot be empty.');
        }
        if ($ttlSeconds < 1) {
            throw new InvalidArgumentException('Lock TTL must be at least 1 second.');
        }

        try {
            $result = $this->redis->set($this->prefixed($key), $owner, ['nx', 'ex' => $ttlSeconds]);
            $this->assertNoLastError('acquire');

            return $result === true;
        } catch (RedisException $e) {
            throw new LockException('Redis lock acquire failed: ' . $e->getMessage(), 0, $e);
        }
    }

    public function release(string $key, string $owner): bool
    {
        if ($key === '' || $owner === '') {
            return false;
        }

        try {
            /** @var mixed $result */
            $result = $this->redis->eval(self::RELEASE_SCRIPT, [$this->prefixed($key), $owner], 1);
            $this->assertNoLastError('release');

            return $result === 1 || $result === '1';
        } catch (RedisException $e) {
            throw new LockException('Redis lock release failed: ' . $e->getMessage(), 0, $e);
        }
    }

    public function forceRelease(string $key): void
    {
        if ($key === '') {
            return;
        }

        try {
            $this->redis->del($this->prefixed($key));
            $this->assertNoLastError('forceRelease');
        } catch (RedisException $e) {
            throw new LockException('Redis lock forceRelease failed: ' . $e->getMessage(), 0, $e);
        }
    }

    public function refresh(string $key, string $owner, int $ttlSeconds): bool
    {
        if ($ttlSeconds < 1) {
            throw new InvalidArgumentException('Lock TTL must be at least 1 second.');
        }
        if ($key === '' || $owner === '') {
            return false;
        }

        try {
            /** @var mixed $result */
            $result = $this->redis->eval(self::REFRESH_SCRIPT, [$this->prefixed($key), $owner, (string) $ttlSeconds], 1);
            $this->assertNoLastError('refresh');

            return $result === 1 || $result === '1';
        } catch (RedisException $e) {
            throw new LockException('Redis lock refresh failed: ' . $e->getMessage(), 0, $e);
        }
    }

    public function ownerOf(string $key): ?string
    {
        if ($key === '') {
            return null;
        }

        try {
            /** @var mixed $value */
            $value = $this->redis->get($this->prefixed($key));
            $this->assertNoLastError('ownerOf');

            return is_string($value) && $value !== '' ? $value : null;
        } catch (RedisException $e) {
            throw new LockException('Redis lock ownerOf failed: ' . $e->getMessage(), 0, $e);
        }
    }

    private function prefixed(string $key): string
    {
        return $this->prefix . $key;
    }

    private function assertNoLastError(string $operation): void
    {
        $error = $this->redis->getLastError();
        if ($error !== null) {
            $this->redis->clearLastError();
            throw new LockException("Redis lock {$operation} failed: {$error}");
        }
    }
}
