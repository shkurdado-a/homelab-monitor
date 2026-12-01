<?php

// Only the values this service changes; everything else falls back to the
// framework defaults.
return [

    'name' => env('APP_NAME', 'Homelab Monitor Notifier'),
    'env' => env('APP_ENV', 'production'),
    'debug' => (bool) env('APP_DEBUG', false),
    'timezone' => 'UTC',
    'key' => env('APP_KEY'),

];
