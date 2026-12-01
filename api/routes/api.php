<?php

use App\Http\Controllers\Api\V1\AlertController;
use App\Http\Controllers\Api\V1\AlertRuleController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\HostController;
use App\Http\Controllers\Api\V1\HostMetricsController;
use App\Http\Controllers\Api\V1\IngestController;
use App\Http\Controllers\Api\V1\SummaryController;
use App\Http\Middleware\AuthenticateHost;
use Illuminate\Support\Facades\Route;

// Liveness probe: proves nginx -> php-fpm -> Laravel works. It must stay free
// of database, Redis and session access so that a slow or restarting
// dependency never marks the API container itself as unhealthy.
Route::get('/health', fn () => response()->json(['status' => 'ok']));

Route::prefix('v1')->group(function () {
    // Agents. The token check runs before the rate limiter, which is keyed by host.
    Route::post('/ingest', IngestController::class)
        ->middleware([AuthenticateHost::class, 'throttle:ingest']);

    // The dashboard. GET /api/v1/csrf-cookie is registered by Sanctum.
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/logout', [AuthController::class, 'logout']);

        Route::get('/summary', SummaryController::class);

        Route::get('/hosts', [HostController::class, 'index']);
        Route::get('/hosts/{host}', [HostController::class, 'show']);
        Route::get('/hosts/{host}/metrics', HostMetricsController::class);

        Route::get('/alerts', [AlertController::class, 'index']);
        Route::apiResource('alert-rules', AlertRuleController::class)->except('show');
    });
});
