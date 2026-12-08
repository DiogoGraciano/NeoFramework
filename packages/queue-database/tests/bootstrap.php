<?php
declare(strict_types=1);

use Composer\Autoload\ClassLoader;

foreach ([
    __DIR__ . '/../vendor/autoload.php',
    __DIR__ . '/../../../vendor/autoload.php',
] as $autoload) {
    if (is_file($autoload)) {
        $loader = require $autoload;
        if ($loader instanceof ClassLoader) {
            if (!array_key_exists('NeoFramework\\QueueDatabase\\', $loader->getPrefixesPsr4())) {
                $loader->addPsr4('NeoFramework\\QueueDatabase\\', __DIR__ . '/../src/');
            }
            if (!array_key_exists('NeoFramework\\QueueDatabase\\Tests\\', $loader->getPrefixesPsr4())) {
                $loader->addPsr4('NeoFramework\\QueueDatabase\\Tests\\', __DIR__ . '/');
            }
        }

        break;
    }
}
