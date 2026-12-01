<?php

use App\Consumer\Attempts;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;

function messageWithDeaths(?array $deaths): AMQPMessage
{
    $message = new AMQPMessage('{}');
    if ($deaths !== null) {
        $message->set('application_headers', new AMQPTable(['x-death' => $deaths]));
    }

    return $message;
}

it('is the first attempt for a message that was never dead-lettered', function () {
    expect(Attempts::of(messageWithDeaths(null), 'notifier.alerts'))->toBe(1)
        ->and(Attempts::of(new AMQPMessage('{}', ['application_headers' => new AMQPTable([])]), 'notifier.alerts'))->toBe(1);
});

it('counts rejections from the work queue and ignores expirations in the retry queue', function () {
    $message = messageWithDeaths([
        ['queue' => 'notifier.alerts.retry', 'reason' => 'expired', 'count' => 3],
        ['queue' => 'notifier.alerts', 'reason' => 'rejected', 'count' => 3],
    ]);

    expect(Attempts::of($message, 'notifier.alerts'))->toBe(4);
});
