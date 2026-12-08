<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Db\BenchDb;
use NeoFramework\Core\Abstract\Controller;
use NeoFramework\Core\Attributes\Route;
use NeoFramework\Core\Response;

final class BenchController extends Controller
{
    public function __construct(private readonly BenchDb $db)
    {
        parent::__construct();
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
    public function db(): Response
    {
        return $this->json($this->db->singleWorld());
    }

    #[Route('/queries', ['GET'], false, 'bench.queries')]
    public function queries(): Response
    {
        $count = BenchDb::clampCount($this->request->getQueryParams()['queries'] ?? null);

        return $this->json($this->db->multipleWorlds($count));
    }

    #[Route('/fortunes', ['GET'], false, 'bench.fortunes')]
    public function fortunes(): Response
    {
        return $this->html($this->db->fortunesHtml());
    }

    #[Route('/updates', ['GET'], false, 'bench.updates')]
    public function updates(): Response
    {
        $count = BenchDb::clampCount($this->request->getQueryParams()['queries'] ?? null);

        return $this->json($this->db->updateWorlds($count));
    }

    #[Route('/cached-queries', ['GET'], false, 'bench.cached')]
    public function cachedQueries(): Response
    {
        $count = BenchDb::clampCount($this->request->getQueryParams()['count'] ?? null);

        return $this->json($this->db->cachedWorlds($count));
    }
}
