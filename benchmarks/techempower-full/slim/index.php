<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../BenchDb.php';

use App\Db\BenchDb;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Factory\AppFactory;
use Slim\ResponseEmitter;

$psr17Factory = new Psr17Factory();
AppFactory::setResponseFactory($psr17Factory);

$app = AppFactory::create();
$app->getRouteCollector()->setCacheFile('/tmp/slim-full-routes.cache.php');

$db = new BenchDb();

$app->get('/json', static function (Request $req, Response $res): Response {
    $res->getBody()->write(json_encode(['message' => 'Hello, World!'], JSON_THROW_ON_ERROR));
    return $res->withHeader('Content-Type', 'application/json');
});

$app->get('/plaintext', static function (Request $req, Response $res): Response {
    $res->getBody()->write('Hello, World!');
    return $res->withHeader('Content-Type', 'text/plain; charset=UTF-8');
});

$app->get('/db', static function (Request $req, Response $res) use ($db): Response {
    $res->getBody()->write(json_encode($db->singleWorld(), JSON_THROW_ON_ERROR));
    return $res->withHeader('Content-Type', 'application/json');
});

$app->get('/queries', static function (Request $req, Response $res) use ($db): Response {
    $count = BenchDb::clampCount($req->getQueryParams()['queries'] ?? null);
    $res->getBody()->write(json_encode($db->multipleWorlds($count), JSON_THROW_ON_ERROR));
    return $res->withHeader('Content-Type', 'application/json');
});

$app->get('/fortunes', static function (Request $req, Response $res) use ($db): Response {
    $res->getBody()->write($db->fortunesHtml());
    return $res->withHeader('Content-Type', 'text/html; charset=UTF-8');
});

$app->get('/updates', static function (Request $req, Response $res) use ($db): Response {
    $count = BenchDb::clampCount($req->getQueryParams()['queries'] ?? null);
    $res->getBody()->write(json_encode($db->updateWorlds($count), JSON_THROW_ON_ERROR));
    return $res->withHeader('Content-Type', 'application/json');
});

$app->get('/cached-queries', static function (Request $req, Response $res) use ($db): Response {
    $count = BenchDb::clampCount($req->getQueryParams()['count'] ?? null);
    $res->getBody()->write(json_encode($db->cachedWorlds($count), JSON_THROW_ON_ERROR));
    return $res->withHeader('Content-Type', 'application/json');
});

$creator = new ServerRequestCreator($psr17Factory, $psr17Factory, $psr17Factory, $psr17Factory);
$emitter = new ResponseEmitter();

$handler = static function () use ($app, $creator, $emitter): void {
    $response = $app->handle($creator->fromGlobals());
    $emitter->emit($response);
};

for ($nbRequests = 0; ; $nbRequests++) {
    $keepRunning = frankenphp_handle_request($handler);
    if (($nbRequests % 1000) === 999) {
        gc_collect_cycles();
    }
    if (!$keepRunning) {
        break;
    }
}
