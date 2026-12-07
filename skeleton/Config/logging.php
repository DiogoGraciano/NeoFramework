<?php
declare(strict_types=1);
return [
    'channel' => env('LOG_CHANNEL') ?: 'system',
    'level' => env('LOG_LEVEL') ?: 'info',
    'format' => env('LOG_FORMAT') ?: 'line',
    'stream' => env('LOG_STREAM') ?: 'stderr',
    'path' => env('LOG_PATH') ?: 'Logs/system.log',
];
