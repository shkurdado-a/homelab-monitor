<?php

namespace App\Consumer;

use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;

/**
 * Reads how many times a message has already been tried.
 *
 * Every time the broker dead-letters a message it adds or updates an entry in
 * the "x-death" header: which queue, why, how many times. A trip through the
 * retry queue therefore leaves a trace, and the consumer needs no counter of
 * its own.
 */
class Attempts
{
    public static function of(AMQPMessage $message, string $queue): int
    {
        $headers = $message->has('application_headers') ? $message->get('application_headers') : null;
        $deaths = $headers instanceof AMQPTable ? ($headers->getNativeData()['x-death'] ?? []) : [];

        $rejections = 0;
        foreach (is_array($deaths) ? $deaths : [] as $death) {
            // Count only rejections from the work queue; expirations in the
            // retry queue are the other half of the same round trip.
            if (is_array($death) && ($death['queue'] ?? null) === $queue && ($death['reason'] ?? null) === 'rejected') {
                $rejections += (int) ($death['count'] ?? 0);
            }
        }

        return $rejections + 1;
    }
}
