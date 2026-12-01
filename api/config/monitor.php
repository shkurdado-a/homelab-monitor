<?php

return [

    /*
    | A host that has not reported for this long is considered down. The agent
    | reports every 30 seconds, so two minutes tolerates three lost reports.
    */
    'host_down_after_sec' => (int) env('MONITOR_HOST_DOWN_AFTER_SEC', 120),

    /*
    | A "container restarted" alert closes by itself after this long, so a
    | container stuck in a restart loop produces one notification per period
    | instead of one per restart.
    */
    'container_restart_quiet_sec' => (int) env('MONITOR_CONTAINER_RESTART_QUIET_SEC', 600),

    /*
    | The dashboard account `php artisan user:create` makes when called
    | without arguments. `make up` does that, so a fresh stack can be logged
    | in to. An existing account is never changed this way.
    */
    'admin' => [
        'email' => env('ADMIN_EMAIL'),
        'password' => env('ADMIN_PASSWORD'),
    ],

    'ingest' => [
        /*
        | Reports per minute accepted from one host. A healthy agent sends two;
        | the headroom lets it replay its buffer after an outage.
        */
        'rate_limit_per_minute' => (int) env('MONITOR_INGEST_RATE_LIMIT', 30),

        // Redis list where accepted metrics wait for the ClickHouse flush.
        'buffer_key' => 'metrics:buffer',
    ],

    'commands' => [
        /*
        | An agent with updates enabled asks for work every ten seconds. A
        | command nobody picked up in this time will not be picked up at all.
        */
        'pending_timeout_sec' => (int) env('MONITOR_COMMAND_PENDING_TIMEOUT_SEC', 180),

        /*
        | Pulling a large image over a slow link takes a while; the agent
        | itself gives a pull twenty minutes.
        */
        'running_timeout_sec' => (int) env('MONITOR_COMMAND_RUNNING_TIMEOUT_SEC', 2700),
    ],

];
