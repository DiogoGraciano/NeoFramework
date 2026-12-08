<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use NeoFramework\Core\Application;
use NeoFramework\Core\Kernel;
use NeoFramework\Core\Runtime\FrankenPhpWorker;
use NeoFramework\Core\Support\ProjectRoot;

ProjectRoot::set(dirname(__DIR__));
Kernel::loadEnv();

(new FrankenPhpWorker((new Application())->boot()))->run(0, 1000);
