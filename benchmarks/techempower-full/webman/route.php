<?php

use App\Db\BenchDb;
use support\Request;
use support\Response;
use Webman\Route;

$db = new BenchDb();

Route::get('/json', static fn () => json(['message' => 'Hello, World!']));
Route::get('/plaintext', static fn () => new Response(200, ['Content-Type' => 'text/plain; charset=UTF-8'], 'Hello, World!'));
Route::get('/db', static fn () => json($db->singleWorld()));
Route::get('/queries', static fn (Request $req) => json($db->multipleWorlds(BenchDb::clampCount($req->get('queries')))));
Route::get('/fortunes', static fn () => new Response(200, ['Content-Type' => 'text/html; charset=UTF-8'], $db->fortunesHtml()));
Route::get('/updates', static fn (Request $req) => json($db->updateWorlds(BenchDb::clampCount($req->get('queries')))));
Route::get('/cached-queries', static fn (Request $req) => json($db->cachedWorlds(BenchDb::clampCount($req->get('count')))));

Route::disableDefaultRoute();
