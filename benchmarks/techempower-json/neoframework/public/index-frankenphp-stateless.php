<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use NeoFramework\Core\Application;
use NeoFramework\Core\Http\ResponseEmitter;
use NeoFramework\Core\Kernel;
use NeoFramework\Core\Request;
use NeoFramework\Core\Support\ProjectRoot;

ProjectRoot::set(dirname(__DIR__));
Kernel::loadEnv();

$application = (new Application())->boot();
$emitter = new ResponseEmitter();

$handler = static function () use ($application, $emitter): void {
    $response = $application->handle(Request::fromGlobals());
    try {
        $emitter->emit($response);
    } finally {
        $response->getBody()->close();
    }
};

for ($handled = 0; ; $handled++) {
    $keepRunning = frankenphp_handle_request($handler);
    if ((($handled + 1) % 1000) === 0) {
        gc_collect_cycles();
    }
    if ($keepRunning !== true) {
        break;
    }
}
