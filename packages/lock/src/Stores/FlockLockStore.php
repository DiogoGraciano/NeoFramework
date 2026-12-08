<?php
declare(strict_types=1);

namespace NeoFramework\Lock\Stores;

use InvalidArgumentException;
use NeoFramework\Core\RateLimit\ClockInterface;
use NeoFramework\Core\RateLimit\SystemClock;
use NeoFramework\Lock\Exceptions\LockException;
use NeoFramework\Lock\LockStoreInterface;

/** Store baseado em arquivos locais coordenado via `flock(..., LOCK_EX)`. */
final readonly class FlockLockStore implements LockStoreInterface
{
    public function __construct(
        private string $directory,
        private ClockInterface $clock = new SystemClock(),
    ) {
        if ($this->directory === '') {
            throw new InvalidArgumentException('Lock directory cannot be empty.');
        }
    }

    public function acquire(string $key, string $owner, int $ttlSeconds): bool
    {
        if ($owner === '') {
            throw new InvalidArgumentException('Lock owner cannot be empty.');
        }
        if ($ttlSeconds < 1) {
            throw new InvalidArgumentException('Lock TTL must be at least 1 second.');
        }

        $path = $this->filePath($key);

        return $this->withLockedFile($path, true, function ($fp) use ($owner, $ttlSeconds): bool {
            if (!is_resource($fp)) {
                return false;
            }

            $payload = $this->readPayload($fp);
            $now = $this->clock->now();
            if ($payload !== null && $payload['expiresAt'] > $now) {
                return false;
            }

            $this->writePayload($fp, $owner, $now + $ttlSeconds);

            return true;
        });
    }

    public function release(string $key, string $owner): bool
    {
        if ($owner === '') {
            return false;
        }

        $path = $this->filePath($key);

        return $this->withLockedFile($path, false, function ($fp) use ($path, $owner): bool {
            if (!is_resource($fp)) {
                return false;
            }

            $payload = $this->readPayload($fp);
            if ($payload === null) {
                $this->clearAndUnlink($fp, $path);

                return false;
            }

            if ($payload['expiresAt'] <= $this->clock->now()) {
                $this->clearAndUnlink($fp, $path);

                return false;
            }

            if ($payload['owner'] !== $owner) {
                return false;
            }

            $this->clearAndUnlink($fp, $path);

            return true;
        });
    }

    public function forceRelease(string $key): void
    {
        $path = $this->filePath($key);

        $this->withLockedFile($path, false, function ($fp) use ($path): void {
            if (is_resource($fp)) {
                $this->clearAndUnlink($fp, $path);
            }
        });
    }

    public function refresh(string $key, string $owner, int $ttlSeconds): bool
    {
        if ($ttlSeconds < 1) {
            throw new InvalidArgumentException('Lock TTL must be at least 1 second.');
        }
        if ($owner === '') {
            return false;
        }

        $path = $this->filePath($key);

        return $this->withLockedFile($path, false, function ($fp) use ($path, $owner, $ttlSeconds): bool {
            if (!is_resource($fp)) {
                return false;
            }

            $payload = $this->readPayload($fp);
            $now = $this->clock->now();
            if ($payload === null || $payload['expiresAt'] <= $now) {
                $this->clearAndUnlink($fp, $path);

                return false;
            }

            if ($payload['owner'] !== $owner) {
                return false;
            }

            $this->writePayload($fp, $owner, $now + $ttlSeconds);

            return true;
        });
    }

    public function ownerOf(string $key): ?string
    {
        $path = $this->filePath($key);

        return $this->withLockedFile($path, false, function ($fp) use ($path): ?string {
            if (!is_resource($fp)) {
                return null;
            }

            $payload = $this->readPayload($fp);
            if ($payload === null || $payload['expiresAt'] <= $this->clock->now()) {
                $this->clearAndUnlink($fp, $path);

                return null;
            }

            return $payload['owner'];
        });
    }

    private function filePath(string $key): string
    {
        if ($key === '') {
            throw new InvalidArgumentException('Lock key cannot be empty.');
        }

        $hash = hash('sha256', $key);
        $safePrefix = preg_replace('/[^a-zA-Z0-9_-]+/', '_', $key) ?? '';
        $safePrefix = trim(substr($safePrefix, 0, 32), '_');
        $filename = ($safePrefix !== '' ? $safePrefix . '-' : '') . $hash . '.lock';

        return rtrim($this->directory, '/\\') . DIRECTORY_SEPARATOR . $filename;
    }

    private function ensureDirectory(): void
    {
        if (is_dir($this->directory)) {
            return;
        }

        if (is_file($this->directory)) {
            throw new LockException("Lock directory path is a regular file: {$this->directory}");
        }

        if (!@mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            throw new LockException("Unable to create lock directory: {$this->directory}");
        }
    }

    /**
     * Abre o arquivo e garante que o `flock` pertence ao inode ativo no path
     * antes de entregar o ponteiro ao callback (evita corrida com `unlink`).
     *
     * @template T
     * @param callable(resource|null): T $callback
     * @return T
     */
    private function withLockedFile(string $path, bool $create, callable $callback): mixed
    {
        if ($create) {
            $this->ensureDirectory();
        } elseif (!is_file($path)) {
            return $callback(null);
        }

        $mode = $create ? 'c+b' : 'r+b';

        while (true) {
            if (!$create && !is_file($path)) {
                return $callback(null);
            }

            $fp = @fopen($path, $mode);
            if ($fp === false) {
                if (!$create && !is_file($path)) {
                    return $callback(null);
                }

                throw new LockException("Unable to open lock file: {$path}");
            }

            if (!flock($fp, LOCK_EX)) {
                fclose($fp);
                throw new LockException("Unable to acquire exclusive file lock: {$path}");
            }

            clearstatcache(true, $path);
            $pathStat = @stat($path);
            $fdStat = fstat($fp);
            if ($pathStat !== false && $fdStat !== false && $pathStat['ino'] === $fdStat['ino'] && $pathStat['dev'] === $fdStat['dev']) {
                try {
                    return $callback($fp);
                } finally {
                    flock($fp, LOCK_UN);
                    fclose($fp);
                }
            }

            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /**
     * @param resource $fp
     * @return array{owner: string, expiresAt: int}|null
     */
    private function readPayload($fp): ?array
    {
        rewind($fp);
        $raw = stream_get_contents($fp);
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }

        $owner = $decoded['owner'] ?? null;
        $expiresAt = $decoded['expiresAt'] ?? null;
        if (!is_string($owner) || $owner === '' || !is_int($expiresAt)) {
            return null;
        }

        return [
            'owner' => $owner,
            'expiresAt' => $expiresAt,
        ];
    }

    /** @param resource $fp */
    private function writePayload($fp, string $owner, int $expiresAt): void
    {
        $encoded = json_encode(['owner' => $owner, 'expiresAt' => $expiresAt], JSON_THROW_ON_ERROR);
        rewind($fp);
        ftruncate($fp, 0);
        if (fwrite($fp, $encoded) === false) {
            throw new LockException('Unable to write lock payload.');
        }
        fflush($fp);
    }

    /** @param resource $fp */
    private function clearAndUnlink($fp, string $path): void
    {
        rewind($fp);
        ftruncate($fp, 0);
        fflush($fp);
        @unlink($path);
    }
}
