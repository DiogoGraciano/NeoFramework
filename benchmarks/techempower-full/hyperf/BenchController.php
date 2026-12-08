<?php

declare(strict_types=1);

namespace App\Controller;

use App\Db\BenchDb;
use App\Db\BenchDbPool;
use Hyperf\HttpMessage\Stream\SwooleStream;
use Hyperf\HttpServer\Contract\RequestInterface;
use Hyperf\HttpServer\Contract\ResponseInterface;
use Psr\Http\Message\ResponseInterface as PsrResponseInterface;

final class BenchController
{
    public function __construct(
        private readonly BenchDbPool $db,
    ) {
    }

    public function jsonTest(ResponseInterface $response): PsrResponseInterface
    {
        return $response->json(['message' => 'Hello, World!']);
    }

    public function plaintext(ResponseInterface $response): PsrResponseInterface
    {
        return $response
            ->withHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->withBody(new SwooleStream('Hello, World!'));
    }

    public function db(ResponseInterface $response): PsrResponseInterface
    {
        return $response->json($this->db->singleWorld());
    }

    public function queries(RequestInterface $request, ResponseInterface $response): PsrResponseInterface
    {
        $count = BenchDb::clampCount($request->query('queries'));

        return $response->json($this->db->multipleWorlds($count));
    }

    public function fortunes(ResponseInterface $response): PsrResponseInterface
    {
        return $response->html($this->db->fortunesHtml());
    }

    public function updates(RequestInterface $request, ResponseInterface $response): PsrResponseInterface
    {
        $count = BenchDb::clampCount($request->query('queries'));

        return $response->json($this->db->updateWorlds($count));
    }

    public function cachedQueries(RequestInterface $request, ResponseInterface $response): PsrResponseInterface
    {
        $count = BenchDb::clampCount($request->query('count'));

        return $response->json($this->db->cachedWorlds($count));
    }
}
