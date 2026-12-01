<?php

namespace App\Outbox;

use App\Models\OutboxEvent;

interface Publisher
{
    /**
     * Publishes a batch and reports the outcome per event.
     *
     * An event counts as published only when the broker has confirmed it AND
     * routed it to at least one queue. Must not throw for a failed event: a
     * broker outage is "every event failed", not an exception.
     *
     * @param  list<OutboxEvent>  $events
     * @return array<string, string|null> event id => null when published, otherwise the reason it was not
     */
    public function publish(array $events): array;
}
