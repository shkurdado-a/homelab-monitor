<?php

use App\Http\Middleware\AuthenticateHost;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The dashboard is a first-party SPA on the same origin: it logs in
        // with a session cookie. Requests without that origin (agents, curl)
        // stay stateless and never touch the session.
        $middleware->statefulApi();

        // Laravel sorts route middleware by a priority list in which the
        // throttle comes early. The ingest limiter is keyed by host, so the
        // host must be resolved first, whatever the order on the route.
        $middleware->prependToPriorityList(
            before: ThrottleRequests::class,
            prepend: AuthenticateHost::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
