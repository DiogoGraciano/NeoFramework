<?php

declare(strict_types=1);

namespace App\Db;

use Swoole\Coroutine\Channel;

/**
 * Coroutine-safe connection pool wrapping the shared TechEmpower BenchDb helper.
 *
 * Each worker maintains up to $maxSize BenchDb instances (each with its own PDO
 * connection and prepared statements) so Swoole coroutines can run PostgreSQL
 * queries concurrently without sharing a single PDO across coroutines.
 */
final class BenchDbPool
{
    private ?Channel $channel = null;
    private int $created = 0;

    /** @var array<int,array{id:int,randomNumber:int}>|null */
    private ?array $worldCache = null;

    public function __construct(private readonly int $maxSize = 16)
    {
    }

    /** @return array{id:int,randomNumber:int} */
    public function singleWorld(): array
    {
        $db = $this->acquire();
        try {
            return $db->singleWorld();
        } finally {
            $this->release($db);
        }
    }

    /** @return list<array{id:int,randomNumber:int}> */
    public function multipleWorlds(int $count): array
    {
        $db = $this->acquire();
        try {
            return $db->multipleWorlds($count);
        } finally {
            $this->release($db);
        }
    }

    /** @return list<array{id:int,randomNumber:int}> */
    public function updateWorlds(int $count): array
    {
        $db = $this->acquire();
        try {
            return $db->updateWorlds($count);
        } finally {
            $this->release($db);
        }
    }

    public function fortunesHtml(): string
    {
        $db = $this->acquire();
        try {
            return $db->fortunesHtml();
        } finally {
            $this->release($db);
        }
    }

    /** @return list<array{id:int,randomNumber:int}> */
    public function cachedWorlds(int $count): array
    {
        if ($this->worldCache === null) {
            $db = $this->acquire();
            try {
                // Warm cache using a single DB query once per worker.
                $this->worldCache = $this->loadAllWorlds($db);
            } finally {
                $this->release($db);
            }
        }

        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $out[] = $this->worldCache[mt_rand(1, 10000)];
        }

        return $out;
    }

    /** @return array<int,array{id:int,randomNumber:int}> */
    private function loadAllWorlds(BenchDb $db): array
    {
        $ref = new \ReflectionMethod($db, 'pdo');
        /** @var \PDO $pdo */
        $pdo = $ref->invoke($db);
        $stmt = $pdo->query('SELECT id, randomnumber FROM world');
        $cache = [];
        while ($row = $stmt->fetch()) {
            $id = (int) $row['id'];
            $cache[$id] = ['id' => $id, 'randomNumber' => (int) $row['randomnumber']];
        }

        return $cache;
    }

    private function acquire(): BenchDb
    {
        if ($this->channel === null) {
            $this->channel = new Channel($this->maxSize);
        }

        if ($this->channel->isEmpty() && $this->created < $this->maxSize) {
            $this->created++;

            return new BenchDb();
        }

        /** @var BenchDb $db */
        $db = $this->channel->pop();

        return $db;
    }

    private function release(BenchDb $db): void
    {
        $this->channel?->push($db);
    }
}
