<?php

use Webman\Route;

Route::get('/json', static function () {
    return json(['message' => 'Hello, World!']);
});

Route::disableDefaultRoute();
