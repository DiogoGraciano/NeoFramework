<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use NeoFramework\Core\Application;
use NeoFramework\Core\Kernel;
use NeoFramework\Core\Runtime\WorkermanWorker;
use NeoFramework\Core\Support\ProjectRoot;

ProjectRoot::set(__DIR__);
Kernel::loadEnv();

(new WorkermanWorker(new Application()))->serve('http://0.0.0.0:8080', workers: 16, reusePort: true);
