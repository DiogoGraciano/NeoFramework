<?php

return [
    'listen' => 'http://0.0.0.0:8080',
    'transport' => 'tcp',
    'context' => [],
    'name' => 'webman',
    'count' => 16,
    'user' => '',
    'group' => '',
    'reusePort' => true,
    'event_loop' => '',
    'stop_timeout' => 2,
    'pid_file' => runtime_path() . '/webman.pid',
    'status_file' => runtime_path() . '/webman.status',
    'stdout_file' => runtime_path() . '/logs/stdout.log',
    'log_file' => runtime_path() . '/logs/workerman.log',
    'max_package_size' => 10 * 1024 * 1024,
];
