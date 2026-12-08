<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Factory\AppFactory;
use Slim\ResponseEmitter;

$psr17Factory = new Psr17Factory();
AppFactory::setResponseFactory($psr17Factory);

$app = AppFactory::create();
$app->getRouteCollector()->setCacheFile('/tmp/slim-routes.cache.php');

$app->get('/json', static function (Request $request, Response $response): Response {
    $response->getBody()->write(json_encode(['message' => 'Hello, World!'], JSON_THROW_ON_ERROR));
    return $response->withHeader('Content-Type', 'application/json');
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
