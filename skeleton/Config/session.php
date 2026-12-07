<?php
declare(strict_types=1);
$secure = env('SESSION_SECURE');
return [
    'same_site' => env('SESSION_SAMESITE') ?: 'Lax',
    'http_only' => (bool) env('SESSION_HTTP_ONLY', true),
    'secure' => is_bool($secure) ? $secure : null,
];
