<?php

declare(strict_types=1);

use App\Controller\BenchController;
use Hyperf\HttpServer\Router\Router;

Router::get('/json', [BenchController::class, 'jsonTest']);
Router::get('/plaintext', [BenchController::class, 'plaintext']);
Router::get('/db', [BenchController::class, 'db']);
Router::get('/queries', [BenchController::class, 'queries']);
Router::get('/fortunes', [BenchController::class, 'fortunes']);
Router::get('/updates', [BenchController::class, 'updates']);
Router::get('/cached-queries', [BenchController::class, 'cachedQueries']);
