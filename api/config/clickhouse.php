<?php

return [

    // The HTTP interface: no extension needed, and easy to fake in tests.
    'url' => env('CLICKHOUSE_URL', 'http://clickhouse:8123'),
    'database' => env('CLICKHOUSE_DATABASE', 'monitor'),
    'username' => env('CLICKHOUSE_USERNAME', 'default'),
    'password' => env('CLICKHOUSE_PASSWORD', ''),
    'timeout_sec' => (int) env('CLICKHOUSE_TIMEOUT', 10),

];
