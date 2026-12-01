<?php

namespace App\Providers;

use App\Http\Middleware\AuthenticateHost;
use App\Outbox\AmqpPublisher;
use App\Outbox\Publisher;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One connection per process, reused across batches.
        $this->app->singleton(Publisher::class, AmqpPublisher::class);
    }

    public function boot(): void
    {
        // Lazy loading in a list endpoint is an N+1 query; fail loudly in
        // development and tests instead of finding out on the Raspberry Pi.
        Model::preventLazyLoading(! $this->app->isProduction());

        // Per host, not per IP: several hosts may share one address behind
        // NAT, and one misbehaving agent must not starve the others.
        RateLimiter::for('ingest', fn (Request $request) => Limit::perMinute(
            config()->integer('monitor.ingest.rate_limit_per_minute')
        )->by('host:'.AuthenticateHost::host($request)->id));

        // Slows down password guessing: per account and address, so a
        // stranger cannot lock the owner out from another IP.
        // A poll every ten seconds plus results; keyed by host like ingest.
        RateLimiter::for('agent-commands', fn (Request $request) => Limit::perMinute(60)
            ->by('agent-commands:'.AuthenticateHost::host($request)->id));

        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)
            ->by('login:'.mb_strtolower((string) $request->input('email')).'|'.$request->ip()));
    }
}
