<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Db\BenchDb;
use CodeIgniter\HTTP\ResponseInterface;

final class BenchController extends BaseController
{
    private static ?BenchDb $db = null;

    private static function db(): BenchDb
    {
        return self::$db ??= new BenchDb();
    }

    public function jsonTest(): ResponseInterface
    {
        return $this->response->setJSON(['message' => 'Hello, World!']);
    }

    public function plaintext(): ResponseInterface
    {
        return $this->response
            ->setContentType('text/plain', 'UTF-8')
            ->setBody('Hello, World!');
    }

    public function dbTest(): ResponseInterface
    {
        return $this->response->setJSON(self::db()->singleWorld());
    }

    public function queries(): ResponseInterface
    {
        $count = BenchDb::clampCount($this->request->getGet('queries'));

        return $this->response->setJSON(self::db()->multipleWorlds($count));
    }

    public function fortunes(): ResponseInterface
    {
        return $this->response
            ->setContentType('text/html', 'UTF-8')
            ->setBody(self::db()->fortunesHtml());
    }

    public function updates(): ResponseInterface
    {
        $count = BenchDb::clampCount($this->request->getGet('queries'));

        return $this->response->setJSON(self::db()->updateWorlds($count));
    }

    public function cachedQueries(): ResponseInterface
    {
        $cache = function_exists('apcu_fetch') ? apcu_fetch('tfb_worlds') : false;
        if (!is_array($cache)) {
            $pdo = new \PDO(
                sprintf('pgsql:host=%s;port=%s;dbname=%s', getenv('DB_HOST') ?: '127.0.0.1', getenv('DB_PORT') ?: '5432', getenv('DB_NAME') ?: 'hello_world'),
                getenv('DB_USER') ?: 'benchmarkdbuser',
                getenv('DB_PASS') ?: 'benchmarkdbpass',
                [\PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC, \PDO::ATTR_PERSISTENT => true],
            );
            $cache = [];
            foreach ($pdo->query('SELECT id, randomnumber FROM world')->fetchAll() as $row) {
                $id = (int) $row['id'];
                $cache[$id] = ['id' => $id, 'randomNumber' => (int) $row['randomnumber']];
            }
            if (function_exists('apcu_store')) {
                apcu_store('tfb_worlds', $cache, 3600);
            }
        }

        $count = BenchDb::clampCount($this->request->getGet('count'));
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $out[] = $cache[mt_rand(1, 10000)];
        }

        return $this->response->setJSON($out);
    }
}
