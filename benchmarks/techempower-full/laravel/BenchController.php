<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Fortune;
use App\Models\World;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class BenchController
{
    /** @var array<int,array{id:int,randomNumber:int}>|null */
    private static ?array $worldCache = null;

    public function jsonTest(): JsonResponse
    {
        return new JsonResponse(['message' => 'Hello, World!']);
    }

    public function plaintext(): Response
    {
        return new Response('Hello, World!', 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    public function db(): JsonResponse
    {
        $row = World::find(mt_rand(1, 10000));

        return new JsonResponse(['id' => (int) $row->id, 'randomNumber' => (int) $row->randomnumber]);
    }

    public function queries(Request $request): JsonResponse
    {
        $count = self::clampCount($request->query('queries'));
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $row = World::find(mt_rand(1, 10000));
            $out[] = ['id' => (int) $row->id, 'randomNumber' => (int) $row->randomnumber];
        }

        return new JsonResponse($out);
    }

    public function fortunes(): Response
    {
        $map = [];
        foreach (Fortune::all() as $row) {
            $map[(int) $row->id] = (string) $row->message;
        }
        $map[0] = 'Additional fortune added at request time.';
        asort($map, SORT_STRING);

        $html = '<!DOCTYPE html><html><head><title>Fortunes</title></head><body><table><tr><th>id</th><th>message</th></tr>';
        foreach ($map as $id => $message) {
            $html .= '<tr><td>' . $id . '</td><td>' . htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</td></tr>';
        }

        return new Response($html . '</table></body></html>', 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    public function updates(Request $request): JsonResponse
    {
        $count = self::clampCount($request->query('queries'));
        $models = [];
        $out = [];

        for ($i = 0; $i < $count; $i++) {
            $model = World::find(mt_rand(1, 10000));
            $model->randomnumber = mt_rand(1, 10000);
            $models[] = $model;
            $out[] = ['id' => (int) $model->id, 'randomNumber' => (int) $model->randomnumber];
        }

        usort($models, static fn (World $a, World $b): int => $a->id <=> $b->id);

        DB::transaction(static function () use ($models): void {
            foreach ($models as $model) {
                $model->save();
            }
        });

        return new JsonResponse($out);
    }

    public function cachedQueries(Request $request): JsonResponse
    {
        if (self::$worldCache === null) {
            $cache = [];
            foreach (World::all() as $row) {
                $id = (int) $row->id;
                $cache[$id] = ['id' => $id, 'randomNumber' => (int) $row->randomnumber];
            }
            self::$worldCache = $cache;
        }

        $count = self::clampCount($request->query('count'));
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $out[] = self::$worldCache[mt_rand(1, 10000)];
        }

        return new JsonResponse($out);
    }

    private static function clampCount(mixed $raw): int
    {
        if (!is_numeric($raw)) return 1;
        $n = (int) $raw;
        return max(1, min(500, $n));
    }
}
