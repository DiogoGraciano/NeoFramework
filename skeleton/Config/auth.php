<?php
declare(strict_types=1);

return [
    'login_throttle' => [
        'limit' => (int) (env('AUTH_LOGIN_THROTTLE_LIMIT') ?: 5),
        'window' => (int) (env('AUTH_LOGIN_THROTTLE_WINDOW') ?: 900),
    ],
    'tokens' => [
        'driver' => env('AUTH_TOKENS_DRIVER', 'memory'),
        'table' => env('AUTH_TOKENS_TABLE', 'auth_access_tokens'),
    ],
    'jwt' => [
        'enabled' => env('AUTH_JWT_ENABLED', false),
        'secret' => (string) env('AUTH_JWT_SECRET', ''),
        'algorithm' => env('AUTH_JWT_ALGORITHM', 'HS256'),
        'issuer' => env('AUTH_JWT_ISSUER'),
        'audience' => env('AUTH_JWT_AUDIENCE'),
        'ttl' => (int) (env('AUTH_JWT_TTL') ?: 3600),
        'leeway' => (int) (env('AUTH_JWT_LEEWAY') ?: 0),
        'stateless' => env('AUTH_JWT_STATELESS', false),
    ],
];
