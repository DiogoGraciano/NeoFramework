<?php

declare(strict_types=1);

namespace App\Db;

use PDO;
use PDOStatement;

/**
 * Shared PDO helper used by NeoFramework (PDO), Webman, Slim, and Symfony
 * for apples-to-apples TechEmpower Round 23 PostgreSQL comparisons.
 */
final class BenchDb
{
    private ?PDO $pdo = null;
    private ?PDOStatement $selectWorld = null;
    private ?PDOStatement $selectFortunes = null;
    private ?PDOStatement $updateWorld = null;

    /** @var array<int,array{id:int,randomNumber:int}>|null */
    private ?array $worldCache = null;

    private function pdo(): PDO
    {
        if ($this->pdo === null) {
            $dsn = sprintf(
                'pgsql:host=%s;port=%s;dbname=%s',
                getenv('DB_HOST') ?: '127.0.0.1',
                getenv('DB_PORT') ?: '5432',
                getenv('DB_NAME') ?: 'hello_world',
            );
            $this->pdo = new PDO(
                $dsn,
                getenv('DB_USER') ?: 'benchmarkdbuser',
                getenv('DB_PASS') ?: 'benchmarkdbpass',
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ],
            );
            $this->selectWorld = $this->pdo->prepare('SELECT id, randomnumber FROM world WHERE id = ?');
            $this->selectFortunes = $this->pdo->prepare('SELECT id, message FROM fortune');
            $this->updateWorld = $this->pdo->prepare('UPDATE world SET randomnumber = ? WHERE id = ?');
        }

        return $this->pdo;
    }

    /** @return array{id:int,randomNumber:int} */
    public function singleWorld(): array
    {
        $this->pdo();
        $id = mt_rand(1, 10000);
        $this->selectWorld->execute([$id]);
        $row = $this->selectWorld->fetch();

        return ['id' => (int) $row['id'], 'randomNumber' => (int) $row['randomnumber']];
    }

    /** @return list<array{id:int,randomNumber:int}> */
    public function multipleWorlds(int $count): array
    {
        $this->pdo();
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $this->selectWorld->execute([mt_rand(1, 10000)]);
            $row = $this->selectWorld->fetch();
            $out[] = ['id' => (int) $row['id'], 'randomNumber' => (int) $row['randomnumber']];
        }

        return $out;
    }

    /** @return list<array{id:int,randomNumber:int}> */
    public function updateWorlds(int $count): array
    {
        $pdo = $this->pdo();
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $this->selectWorld->execute([mt_rand(1, 10000)]);
            $row = $this->selectWorld->fetch();
            $rows[] = [
                'id' => (int) $row['id'],
                'randomNumber' => mt_rand(1, 10000),
            ];
        }

        // Order updates by id inside one transaction to prevent PostgreSQL deadlocks.
        $sorted = $rows;
        usort($sorted, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        $pdo->beginTransaction();
        try {
            foreach ($sorted as $row) {
                $this->updateWorld->execute([$row['randomNumber'], $row['id']]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return $rows;
    }

    /** @return string HTML page */
    public function fortunesHtml(): string
    {
        $this->pdo();
        $this->selectFortunes->execute();
        $rows = $this->selectFortunes->fetchAll(PDO::FETCH_KEY_PAIR);
        $rows[0] = 'Additional fortune added at request time.';
        asort($rows, SORT_STRING);

        $html = '<!DOCTYPE html><html><head><title>Fortunes</title></head><body><table><tr><th>id</th><th>message</th></tr>';
        foreach ($rows as $id => $message) {
            $html .= '<tr><td>' . $id . '</td><td>' . htmlspecialchars((string) $message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</td></tr>';
        }

        return $html . '</table></body></html>';
    }

    /** @return list<array{id:int,randomNumber:int}> */
    public function cachedWorlds(int $count): array
    {
        if ($this->worldCache === null) {
            $pdo = $this->pdo();
            $stmt = $pdo->query('SELECT id, randomnumber FROM world');
            $cache = [];
            foreach ($stmt->fetchAll() as $row) {
                $id = (int) $row['id'];
                $cache[$id] = ['id' => $id, 'randomNumber' => (int) $row['randomnumber']];
            }
            $this->worldCache = $cache;
        }

        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $out[] = $this->worldCache[mt_rand(1, 10000)];
        }

        return $out;
    }

    public static function clampCount(mixed $raw): int
    {
        if (!is_numeric($raw)) {
            return 1;
        }
        $n = (int) $raw;
        if ($n < 1) {
            return 1;
        }
        if ($n > 500) {
            return 500;
        }

        return $n;
    }
}
