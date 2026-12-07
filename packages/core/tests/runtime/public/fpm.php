<?php

declare(strict_types=1);

/** Front controller FPM da aplicação-sonda. */
foreach ([
    __DIR__ . '/../../../vendor/autoload.php',
    __DIR__ . '/../../../../../vendor/autoload.php',
] as $autoload) {
    if (is_file($autoload)) {
        require $autoload;

        break;
    }
}

use NeoFramework\Core\Kernel;
use NeoFramework\Core\Support\ProjectRoot;

ProjectRoot::set(dirname(__DIR__));
Kernel::init();
