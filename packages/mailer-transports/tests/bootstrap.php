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
            if (!array_key_exists('NeoFramework\\MailerTransports\\', $loader->getPrefixesPsr4())) {
                $loader->addPsr4('NeoFramework\\MailerTransports\\', __DIR__ . '/../src/');
            }
            if (!array_key_exists('NeoFramework\\MailerTransports\\Tests\\', $loader->getPrefixesPsr4())) {
                $loader->addPsr4('NeoFramework\\MailerTransports\\Tests\\', __DIR__ . '/');
            }
        }

        break;
    }
}
