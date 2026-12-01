<?php

return [

    'default' => env('DB_CONNECTION', 'pgsql'),

    'connections' => [

        /*
        | The notifier owns this database. It never reads the monitor's tables:
        | everything it knows about an alert arrives inside the event.
        */
        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', 'postgres'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'notifier'),
            'username' => env('DB_USERNAME', 'notifier'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('DB_SSLMODE', 'prefer'),
        ],

    ],

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

];
