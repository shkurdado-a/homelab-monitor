<?php

use App\Jobs\CheckHostsDown;
use App\Jobs\CheckImageUpdates;
use App\Jobs\EvaluateAlertRules;
use App\Jobs\ExpireAgentCommands;
use App\Jobs\FlushMetrics;
use Illuminate\Support\Facades\Schedule;

// The scheduler only puts jobs on the queue; Horizon workers run them. A slow
// job therefore never delays the next tick.

Schedule::job(new FlushMetrics)->everyFiveSeconds();

Schedule::job(new CheckHostsDown)->everyMinute();

Schedule::job(new EvaluateAlertRules)->everyMinute();

Schedule::job(new CheckImageUpdates)->hourly();

Schedule::job(new ExpireAgentCommands)->everyMinute();

Schedule::command('horizon:snapshot')->everyFiveMinutes();
