<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Db\BenchDb;
use App\Orm\FortuneTable;
use App\Orm\WorldRow;
use App\Orm\WorldTable;
use Diogodg\Neoorm\DatabaseConfig;
use Diogodg\Neoorm\Query\Database;
use NeoFramework\Core\Abstract\Controller;
use NeoFramework\Core\Attributes\Route;
use NeoFramework\Core\Response;

use function Diogodg\Neoorm\Query\eq;

final class OrmBenchController extends Controller
{
    private ?Database $db = null;
    private readonly WorldTable $world;
    private readonly FortuneTable $fortune;

    /** @var array<int,array{id:int,randomNumber:int}>|null */
    private ?array $worldCache = null;

    public function __construct()
    {
        parent::__construct();
        $this->world = new WorldTable();
        $this->fortune = new FortuneTable();
    }

    private function db(): Database
    {
        if ($this->db === null) {
            $config = new DatabaseConfig(
                driver: 'pgsql',
                host: getenv('DB_HOST') ?: '127.0.0.1',
                port: getenv('DB_PORT') ?: '5432',
                database: getenv('DB_NAME') ?: 'hello_world',
                user: getenv('DB_USER') ?: 'benchmarkdbuser',
                password: getenv('DB_PASS') ?: 'benchmarkdbpass',
            );
            $this->db = Database::fromConfig($config);
        }

        return $this->db;
    }

    #[Route('/json', ['GET'], false, 'bench.json')]
    public function jsonTest(): Response
    {
        return $this->json(['message' => 'Hello, World!']);
    }

    #[Route('/plaintext', ['GET'], false, 'bench.plaintext')]
    public function plaintext(): Response
    {
        return $this->text('Hello, World!');
    }

    #[Route('/db', ['GET'], false, 'bench.db')]
    public function dbTest(): Response
    {
        $row = $this->db()
            ->select()
            ->from($this->world)
            ->where(eq($this->world->id, mt_rand(1, 10000)))
            ->oneOrFail();

        return $this->json($row->toBenchArray());
    }

    #[Route('/queries', ['GET'], false, 'bench.queries')]
    public function queries(): Response
    {
        $count = BenchDb::clampCount($this->request->getQueryParams()['queries'] ?? null);
        $db = $this->db();
        $base = $db->select()->from($this->world);
        $out = [];

        for ($i = 0; $i < $count; $i++) {
            $row = $base->where(eq($this->world->id, mt_rand(1, 10000)))->oneOrFail();
            $out[] = $row->toBenchArray();
        }

        return $this->json($out);
    }

    #[Route('/fortunes', ['GET'], false, 'bench.fortunes')]
    public function fortunes(): Response
    {
        $rows = $this->db()->select()->from($this->fortune)->all();
        $map = [];
        foreach ($rows as $row) {
            $map[$row->id] = $row->message;
        }
        $map[0] = 'Additional fortune added at request time.';
        asort($map, SORT_STRING);

        $html = '<!DOCTYPE html><html><head><title>Fortunes</title></head><body><table><tr><th>id</th><th>message</th></tr>';
        foreach ($map as $id => $message) {
            $html .= '<tr><td>' . $id . '</td><td>' . htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</td></tr>';
        }

        return $this->html($html . '</table></body></html>');
    }

    #[Route('/updates', ['GET'], false, 'bench.updates')]
    public function updates(): Response
    {
        $count = BenchDb::clampCount($this->request->getQueryParams()['queries'] ?? null);
        $db = $this->db();
        $baseSelect = $db->select()->from($this->world);
        $rows = [];

        for ($i = 0; $i < $count; $i++) {
            $row = $baseSelect->where(eq($this->world->id, mt_rand(1, 10000)))->oneOrFail();
            $rows[] = ['id' => $row->id, 'randomNumber' => mt_rand(1, 10000)];
        }

        $sorted = $rows;
        usort($sorted, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        $world = $this->world;
        $db->transaction(static function () use ($db, $world, $sorted): void {
            foreach ($sorted as $row) {
                $db->update($world)
                    ->set(['randomnumber' => $row['randomNumber']])
                    ->where(eq($world->id, $row['id']))
                    ->execute();
            }
        });

        return $this->json($rows);
    }

    #[Route('/cached-queries', ['GET'], false, 'bench.cached')]
    public function cachedQueries(): Response
    {
        if ($this->worldCache === null) {
            $cache = [];
            /** @var WorldRow $row */
            foreach ($this->db()->select()->from($this->world)->all() as $row) {
                $cache[$row->id] = $row->toBenchArray();
            }
            $this->worldCache = $cache;
        }

        $count = BenchDb::clampCount($this->request->getQueryParams()['count'] ?? null);
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $out[] = $this->worldCache[mt_rand(1, 10000)];
        }

        return $this->json($out);
    }
}
