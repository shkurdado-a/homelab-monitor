<?php

use App\Http\Controllers\Api\V1\AgentCommandController;
use App\Http\Controllers\Api\V1\AlertController;
use App\Http\Controllers\Api\V1\AlertRuleController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\HostController;
use App\Http\Controllers\Api\V1\HostMetricsController;
use App\Http\Controllers\Api\V1\IngestController;
use App\Http\Controllers\Api\V1\SummaryController;
use App\Http\Controllers\Api\V1\UpdateController;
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

    // Agents that accept update commands ask for work and report the outcome.
    Route::middleware([AuthenticateHost::class, 'throttle:agent-commands'])->prefix('agent/commands')->group(function () {
        Route::post('/claim', [AgentCommandController::class, 'claim']);
        Route::post('/{command}/progress', [AgentCommandController::class, 'progress'])->whereUuid('command');
        Route::post('/{command}/result', [AgentCommandController::class, 'result'])->whereUuid('command');
    });

    // The dashboard. GET /api/v1/csrf-cookie is registered by Sanctum.
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/logout', [AuthController::class, 'logout']);

        Route::get('/summary', SummaryController::class);

        Route::get('/hosts', [HostController::class, 'index']);
        Route::get('/hosts/{host}', [HostController::class, 'show']);
        Route::get('/hosts/{host}/metrics', HostMetricsController::class);
        Route::get('/hosts/{host}/packages', [UpdateController::class, 'packages']);

        Route::get('/containers/{container}/update', [UpdateController::class, 'show']);
        Route::post('/containers/{container}/update', [UpdateController::class, 'update']);
        Route::post('/containers/{container}/rollback', [UpdateController::class, 'rollback']);
        Route::get('/commands/{command}', [UpdateController::class, 'command']);

        Route::get('/alerts', [AlertController::class, 'index']);
        Route::apiResource('alert-rules', AlertRuleController::class)->except('show');
    });
});
