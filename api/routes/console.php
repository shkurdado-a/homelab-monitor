<?php

use App\Jobs\CheckHostsDown;
use App\Jobs\FlushMetrics;
use Illuminate\Support\Facades\Schedule;

// The scheduler only puts jobs on the queue; Horizon workers run them. A slow
// job therefore never delays the next tick.

Schedule::job(new FlushMetrics)->everyFiveSeconds();

Schedule::job(new CheckHostsDown)->everyMinute();

Schedule::command('horizon:snapshot')->everyFiveMinutes();
