<?php
declare(strict_types=1);
return ['driver' => env('QUEUE_DRIVER') ?: 'files', 'files' => ['path' => env('JOBS_STORAGE_PATH') ?: sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'neoframework_jobs', 'default_ttl' => (int) (env('QUEUE_DEFAULT_TTL') ?: 86400), 'lock_ttl' => (int) (env('QUEUE_LOCK_TTL') ?: 60)], 'redis' => ['host' => env('REDIS_HOST', ''), 'port' => (int) (env('REDIS_PORT') ?: 6379), 'password' => env('REDIS_PASSWORD', ''), 'prefix' => env('QUEUE_REDIS_PREFIX', 'neoframework:jobs:')]];
