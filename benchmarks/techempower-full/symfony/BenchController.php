<?php

declare(strict_types=1);

namespace App\Controller;

use App\Db\BenchDb;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class BenchController
{
    public function __construct(private readonly BenchDb $db)
    {
    }

    #[Route('/json', name: 'bench_json', methods: ['GET'])]
    public function jsonTest(): JsonResponse
    {
        return new JsonResponse(['message' => 'Hello, World!']);
    }

    #[Route('/plaintext', name: 'bench_plaintext', methods: ['GET'])]
    public function plaintext(): Response
    {
        return new Response('Hello, World!', 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    #[Route('/db', name: 'bench_db', methods: ['GET'])]
    public function db(): JsonResponse
    {
        return new JsonResponse($this->db->singleWorld());
    }

    #[Route('/queries', name: 'bench_queries', methods: ['GET'])]
    public function queries(Request $request): JsonResponse
    {
        $count = BenchDb::clampCount($request->query->get('queries'));

        return new JsonResponse($this->db->multipleWorlds($count));
    }

    #[Route('/fortunes', name: 'bench_fortunes', methods: ['GET'])]
    public function fortunes(): Response
    {
        return new Response($this->db->fortunesHtml(), 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    #[Route('/updates', name: 'bench_updates', methods: ['GET'])]
    public function updates(Request $request): JsonResponse
    {
        $count = BenchDb::clampCount($request->query->get('queries'));

        return new JsonResponse($this->db->updateWorlds($count));
    }

    #[Route('/cached-queries', name: 'bench_cached', methods: ['GET'])]
    public function cachedQueries(Request $request): JsonResponse
    {
        $count = BenchDb::clampCount($request->query->get('count'));

        return new JsonResponse($this->db->cachedWorlds($count));
    }
}
