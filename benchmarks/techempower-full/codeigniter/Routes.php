<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->get('json', 'BenchController::jsonTest');
$routes->get('plaintext', 'BenchController::plaintext');
$routes->get('db', 'BenchController::dbTest');
$routes->get('queries', 'BenchController::queries');
$routes->get('fortunes', 'BenchController::fortunes');
$routes->get('updates', 'BenchController::updates');
$routes->get('cached-queries', 'BenchController::cachedQueries');
