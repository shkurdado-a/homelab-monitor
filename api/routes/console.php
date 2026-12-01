<?php

use App\Jobs\CheckHostsDown;
use Illuminate\Support\Facades\Schedule;

// Runs inside the scheduler process for now; moves to the queue together
// with the other jobs once Horizon is in place.
Schedule::call(fn () => dispatch_sync(new CheckHostsDown))
    ->name('check-hosts-down')
    ->everyMinute()
    ->withoutOverlapping();
