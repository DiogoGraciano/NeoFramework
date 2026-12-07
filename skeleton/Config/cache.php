<?php
declare(strict_types=1);
return ['adapter' => env('CACHE_ADAPTER') ?: 'filesystem', 'redis' => ['host' => env('REDIS_HOST', ''), 'port' => (int) (env('REDIS_PORT') ?: 6379), 'password' => env('REDIS_PASSWORD', '')], 'memcached' => ['host' => env('MEMCACHED_HOST', ''), 'port' => (int) (env('MEMCACHED_PORT') ?: 11211), 'user' => env('MEMCACHED_USER', ''), 'password' => env('MEMCACHED_PASSWORD', '')]];
