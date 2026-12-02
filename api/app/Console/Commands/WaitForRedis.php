<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Run before a long-lived worker: `php artisan redis:wait && exec php artisan horizon`.
 *
 * Compose starts services in dependency order, but a restarted Docker daemon
 * starts every container at once. A worker that finds no Redis in its first
 * second exits, Docker restarts it, and the monitor reports a container
 * restart that was nothing but a race.
 */
class WaitForRedis extends Command
{
    protected $signature = 'redis:wait {--timeout=60 : Seconds to keep trying}';

    protected $description = 'Wait until Redis accepts connections';

    public function handle(): int
    {
        $deadline = now()->addSeconds((int) $this->option('timeout'));

        while (true) {
            try {
                Redis::connection()->client()->ping();

                return self::SUCCESS;
            } catch (Throwable $e) {
                if (now()->gte($deadline)) {
                    $this->error("Redis is still unreachable: {$e->getMessage()}");

                    return self::FAILURE;
                }
                // A failed connection is cached by the manager.
                Redis::purge();
                Sleep::for(1)->second();
            }
        }
    }
}
