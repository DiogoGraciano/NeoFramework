<?php
declare(strict_types=1);
return ['disk' => env('FILESYSTEM_DISK') ?: 'local', 'root_path' => env('FILESYSTEM_ROOT') ?: 'public/assets', 's3' => ['client' => ['version' => env('AWS_VERSION') ?: 'latest', 'region' => env('AWS_REGION', '')], 'bucket' => env('AWS_BUCKETNAME', '')]];
