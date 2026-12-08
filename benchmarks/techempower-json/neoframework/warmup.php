<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use NeoFramework\Core\Config\ConfigRepository;
use NeoFramework\Core\RouteCache;
use NeoFramework\Core\Support\ProjectRoot;

ProjectRoot::set(__DIR__);
ConfigRepository::fromRoot()->cache();
RouteCache::store(RouteCache::build());
echo "NeoFramework config & routes cached.\n";
