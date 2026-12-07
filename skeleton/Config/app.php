<?php
declare(strict_types=1);
return ['environment' => env('ENVIRONMENT') ?: 'dev', 'url' => env('APP_URL', '')];
