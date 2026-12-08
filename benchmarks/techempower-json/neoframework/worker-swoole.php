<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use NeoFramework\Core\Application;
use NeoFramework\Core\Kernel;
use NeoFramework\Core\Runtime\SwooleWorker;
use NeoFramework\Core\Support\ProjectRoot;

ProjectRoot::set(__DIR__);
Kernel::loadEnv();

(new SwooleWorker(new Application()))->serve('0.0.0.0', 8080, [
    'worker_num' => 16,
    'enable_coroutine' => false,
    'enable_reuse_port' => true,
    'log_level' => SWOOLE_LOG_ERROR,
    'open_tcp_nodelay' => true,
    'http_compression' => false,
]);
