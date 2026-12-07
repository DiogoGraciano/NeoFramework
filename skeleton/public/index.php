<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

\NeoFramework\Core\Support\ProjectRoot::set(dirname(__DIR__));

use NeoFramework\Core\Kernel;

Kernel::init();
