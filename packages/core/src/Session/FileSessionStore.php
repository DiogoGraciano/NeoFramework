<?php

declare(strict_types=1);

namespace NeoFramework\Core\Session;

/**
 * Armazenamento de sessão em arquivos (JSON atômico via arquivo temporário + rename),
 * seguro para múltiplos workers e corrotinas Swoole (`SWOOLE_HOOK_FILE`).
 */
final class FileSessionStore implements SessionStoreInterface
{
    private readonly string $directory;

    public function __construct(?string $directory = null)
    {
        $this->directory = rtrim($directory ?? (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'neoframework-sessions'), '/\\');
        if (!is_dir($this->directory)) {
            @mkdir($this->directory, 0700, true);
        }
    }

    public function read(string $id): ?array
    {
        $path = $this->pathFor($id);
        if ($path === null || !is_file($path)) {
            return null;
        }

        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['expiresAt'], $decoded['data']) || !is_int($decoded['expiresAt']) || !is_array($decoded['data'])) {
            return null;
        }

        if ($decoded['expiresAt'] < time()) {
            @unlink($path);

            return null;
        }

        return $decoded['data'];
    }

    public function write(string $id, array $data, int $ttlSeconds): void
    {
        $path = $this->pathFor($id);
        if ($path === null) {
            return;
        }

        if (!is_dir($this->directory)) {
            @mkdir($this->directory, 0700, true);
        }

        $payload = json_encode([
            'expiresAt' => time() + max(1, $ttlSeconds),
            'data' => $data,
        ], JSON_THROW_ON_ERROR);

        $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($tmp, $payload, LOCK_EX) !== false) {
            @chmod($tmp, 0600);
            if (!@rename($tmp, $path)) {
                @unlink($tmp);
            }
        }
    }

    public function destroy(string $id): void
    {
        $path = $this->pathFor($id);
        if ($path !== null && is_file($path)) {
            @unlink($path);
        }
    }

    private function pathFor(string $id): ?string
    {
        if ($id === '' || preg_match('/^[A-Za-z0-9,-]{16,256}$/', $id) !== 1) {
            return null;
        }

        return $this->directory . DIRECTORY_SEPARATOR . 'sess_' . $id . '.json';
    }
}
