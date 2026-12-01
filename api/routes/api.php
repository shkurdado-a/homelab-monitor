<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Liveness probe: proves nginx -> php-fpm -> Laravel works. It must stay free
// of database, Redis and session access so that a slow or restarting
// dependency never marks the API container itself as unhealthy.
Route::get('/health', fn () => response()->json(['status' => 'ok']));

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');
