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
            if (!array_key_exists('NeoFramework\\Inspector\\', $loader->getPrefixesPsr4())) {
                $loader->addPsr4('NeoFramework\\Inspector\\', __DIR__ . '/../src/');
            }
            if (!array_key_exists('NeoFramework\\Inspector\\Tests\\', $loader->getPrefixesPsr4())) {
                $loader->addPsr4('NeoFramework\\Inspector\\Tests\\', __DIR__ . '/');
            }
        }

        break;
    }
}
