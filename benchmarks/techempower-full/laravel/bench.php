<?php

use App\Http\Controllers\BenchController;
use Illuminate\Support\Facades\Route;

Route::get('/json', [BenchController::class, 'jsonTest']);
Route::get('/plaintext', [BenchController::class, 'plaintext']);
Route::get('/db', [BenchController::class, 'db']);
Route::get('/queries', [BenchController::class, 'queries']);
Route::get('/fortunes', [BenchController::class, 'fortunes']);
Route::get('/updates', [BenchController::class, 'updates']);
Route::get('/cached-queries', [BenchController::class, 'cachedQueries']);
