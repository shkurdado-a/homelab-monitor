<?php

namespace App\Channels;

use Illuminate\Support\Facades\Log;

/**
 * Writes notifications to the log. The default when no Telegram bot is
 * configured, so the pipeline works out of the box in development.
 */
class LogChannel implements Channel
{
    public function name(): string
    {
        return 'log';
    }

    public function send(string $html): void
    {
        Log::info('Notification: '.html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5));
    }
}
