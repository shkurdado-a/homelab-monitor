<?php

return [

    'host' => env('RABBITMQ_HOST', 'rabbitmq'),
    'port' => (int) env('RABBITMQ_PORT', 5672),
    'user' => env('RABBITMQ_USER', 'guest'),
    'password' => env('RABBITMQ_PASSWORD', 'guest'),
    'vhost' => env('RABBITMQ_VHOST', '/'),

    /*
    | Queues and exchanges are declared by the broker from a definitions file
    | (deploy/rabbitmq/definitions.json). The names here must match it.
    */
    'queue' => env('RABBITMQ_QUEUE', 'notifier.alerts'),
    'dead_exchange' => env('RABBITMQ_DEAD_EXCHANGE', 'notifier.dead'),

    // Unacknowledged messages the broker may hand to this consumer at once.
    'prefetch' => (int) env('RABBITMQ_PREFETCH', 10),

];
