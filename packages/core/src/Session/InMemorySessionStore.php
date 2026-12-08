<?php

declare(strict_types=1);

namespace NeoFramework\Core\Session;

/**
 * Armazenamento de sessão em memória para testes e workers únicos.
 */
final class InMemorySessionStore implements SessionStoreInterface
{
    /** @var array<string,array{data:array<string,mixed>,expiresAt:int}> */
    private array $records = [];

    public function read(string $id): ?array
    {
        $record = $this->records[$id] ?? null;
        if ($record === null) {
            return null;
        }
        if ($record['expiresAt'] < time()) {
            unset($this->records[$id]);

            return null;
        }

        return $record['data'];
    }

    public function write(string $id, array $data, int $ttlSeconds): void
    {
        $this->records[$id] = [
            'data' => $data,
            'expiresAt' => time() + max(1, $ttlSeconds),
        ];
    }

    public function destroy(string $id): void
    {
        unset($this->records[$id]);
    }
}
