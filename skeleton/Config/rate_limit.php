<?php
declare(strict_types=1);
// `?:` e não o default do env(): uma chave declarada vazia no .env devolve ""
// e a configuração tipada recusaria o valor no bootstrap.
return ['store' => env('RATE_LIMIT_STORE') ?: 'cache', 'strategy' => env('RATE_LIMIT_STRATEGY') ?: 'fixed_window', 'on_failure' => env('RATE_LIMIT_ON_FAILURE') ?: 'open', 'redis' => ['host' => env('RATE_LIMIT_REDIS_HOST') ?: (env('REDIS_HOST') ?: ''), 'port' => (int) (env('RATE_LIMIT_REDIS_PORT') ?: env('REDIS_PORT') ?: 6379), 'password' => env('RATE_LIMIT_REDIS_PASSWORD') ?: (env('REDIS_PASSWORD') ?: ''), 'prefix' => env('RATE_LIMIT_REDIS_PREFIX') ?: 'neoframework:rl:', 'timeout' => (float) (env('RATE_LIMIT_REDIS_TIMEOUT') ?: 0.5)], 'policies' => ['login' => ['limit' => 5, 'window' => 900, 'key' => 'ip'], 'api' => ['limit' => 60, 'window' => 60, 'key' => 'user_or_ip']]];
