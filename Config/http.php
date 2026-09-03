<?php
declare(strict_types=1);
$list = static fn (mixed $value): array => is_string($value) && trim($value) !== '' ? array_values(array_filter(array_map('trim', explode(',', $value)))) : [];
return ['base_path' => env('APP_BASE_PATH'), 'trusted_proxies' => $list(env('TRUSTED_PROXIES', '')), 'trusted_hosts' => $list(env('TRUSTED_HOSTS', ''))];
