<?php
declare(strict_types=1);
$list = static fn (mixed $value, array $default = []): array => is_string($value) && trim($value) !== '' ? array_values(array_filter(array_map('trim', explode(',', $value)))) : $default;
return ['enabled' => (bool) env('CORS_ENABLED', false), 'allowed_origins' => $list(env('CORS_ORIGINS'), ['*']), 'allowed_methods' => $list(env('CORS_METHODS'), ['GET', 'POST', 'PUT', 'DELETE', 'OPTIONS', 'PATCH']), 'allowed_headers' => $list(env('CORS_HEADERS'), ['Content-Type', 'Authorization', 'X-Requested-With', 'Accept', 'Origin']), 'exposed_headers' => $list(env('CORS_EXPOSED_HEADERS')), 'max_age' => (int) (env('CORS_MAX_AGE') ?: 86400), 'allow_credentials' => (bool) env('CORS_CREDENTIALS', false)];
