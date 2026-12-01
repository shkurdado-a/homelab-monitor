<?php

return [

    /*
    | Where notifications go: "telegram" or "log". With no bot token
    | configured the service falls back to "log", so the whole pipeline can be
    | run and tested locally without a Telegram account.
    */
    'channel' => env('NOTIFIER_CHANNEL', env('TELEGRAM_BOT_TOKEN') ? 'telegram' : 'log'),

    // Delivery attempts per event before it is parked in the dead-letter queue.
    'max_attempts' => (int) env('NOTIFIER_MAX_ATTEMPTS', 5),

    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'chat_id' => env('TELEGRAM_CHAT_ID'),
        'base_url' => env('TELEGRAM_BASE_URL', 'https://api.telegram.org'),
        'timeout_sec' => (int) env('TELEGRAM_TIMEOUT', 10),
    ],

];
