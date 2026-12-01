<?php

namespace App\Channels;

interface Channel
{
    /** Short name stored with every delivery, e.g. "telegram". */
    public function name(): string;

    /**
     * Delivers a message or throws DeliveryFailed.
     *
     * @param  string  $html  message text; only the tags Telegram accepts
     */
    public function send(string $html): void;
}
