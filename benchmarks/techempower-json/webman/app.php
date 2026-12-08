<?php

return [
    'debug' => false,
    'error_reporting' => 0,
    'default_timezone' => 'UTC',
    'request_class' => \support\Request::class,
    'public_path' => base_path() . DIRECTORY_SEPARATOR . 'public',
    'runtime_path' => base_path(false) . DIRECTORY_SEPARATOR . 'runtime',
    'controller_suffix' => 'Controller',
    'controller_reuse' => true,
];
