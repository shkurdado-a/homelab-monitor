<?php

return [

    'host' => env('RABBITMQ_HOST', 'rabbitmq'),
    'port' => (int) env('RABBITMQ_PORT', 5672),
    'user' => env('RABBITMQ_USER', 'guest'),
    'password' => env('RABBITMQ_PASSWORD', 'guest'),
    'vhost' => env('RABBITMQ_VHOST', '/'),

    /*
    | The topic exchange every domain event is published to, with the event
    | type as the routing key. The exchange, the queues and their bindings are
    | declared by the broker itself from a definitions file, not by this app:
    | a publisher should not need to know who is listening.
    */
    'exchange' => env('RABBITMQ_EXCHANGE', 'monitor.events'),

    // How long to wait for the broker to confirm a batch.
    'confirm_timeout_sec' => (float) env('RABBITMQ_CONFIRM_TIMEOUT', 5),

];
