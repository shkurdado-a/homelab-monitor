<?php

use App\Channels\Channel;
use App\Channels\DeliveryFailed;
use App\Consumer\EventHandler;
use App\Consumer\Outcome;
use App\Models\Delivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Fakes\FakeChannel;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->channel = new FakeChannel;
    $this->app->instance(Channel::class, $this->channel);
    $this->handler = app(EventHandler::class);
});

function processed(): int
{
    return DB::table('processed_events')->count();
}

it('delivers an event, remembers it and asks for an ack', function () {
    $event = monitorEvent();

    $outcome = $this->handler->handle(json_encode($event), attempt: 1);

    expect($outcome)->toBe(Outcome::Done)
        ->and($this->channel->sent)->toHaveCount(1)
        ->and($this->channel->sent[0])->toContain('Host down: pi')
        ->and(DB::table('processed_events')->value('event_id'))->toBe($event['event_id']);

    $delivery = Delivery::query()->sole();
    expect($delivery->status)->toBe('sent')
        ->and($delivery->channel)->toBe('fake')
        ->and($delivery->attempt)->toBe(1);
});

it('sends nothing when the same event arrives a second time', function () {
    $body = json_encode(monitorEvent());

    $first = $this->handler->handle($body, attempt: 1);
    $second = $this->handler->handle($body, attempt: 1);

    // Both are acknowledged; only one reached a human.
    expect($first)->toBe(Outcome::Done)
        ->and($second)->toBe(Outcome::Done)
        ->and($this->channel->sent)->toHaveCount(1)
        ->and(processed())->toBe(1)
        ->and(Delivery::query()->count())->toBe(1);
});

it('treats events with different ids as different, even with equal content', function () {
    $this->handler->handle(json_encode(monitorEvent()), attempt: 1);
    $this->handler->handle(json_encode(monitorEvent()), attempt: 1);

    expect($this->channel->sent)->toHaveCount(2);
});

it('asks for a retry and leaves the event unprocessed when delivery fails', function () {
    $this->channel->failWith = new DeliveryFailed('Telegram answered 502: Bad Gateway');
    $event = monitorEvent();

    $outcome = $this->handler->handle(json_encode($event), attempt: 1);

    expect($outcome)->toBe(Outcome::Retry)
        // The claim was rolled back, otherwise the retry would be skipped
        // as a duplicate and the notification lost.
        ->and(processed())->toBe(0);

    $delivery = Delivery::query()->sole();
    expect($delivery->status)->toBe('failed')
        ->and($delivery->error)->toBe('Telegram answered 502: Bad Gateway');
});

it('delivers on a later attempt after earlier failures', function () {
    $body = json_encode(monitorEvent());
    $this->channel->failWith = new DeliveryFailed('timeout');
    $this->handler->handle($body, attempt: 1);
    $this->handler->handle($body, attempt: 2);

    $this->channel->failWith = null;
    $outcome = $this->handler->handle($body, attempt: 3);

    expect($outcome)->toBe(Outcome::Done)
        ->and($this->channel->sent)->toHaveCount(1)
        ->and(Delivery::query()->orderBy('id')->pluck('status', 'attempt')->all())
        ->toBe([1 => 'failed', 2 => 'failed', 3 => 'sent']);
});

it('gives up after the fifth failed attempt', function () {
    $this->channel->failWith = new DeliveryFailed('Telegram answered 401: Unauthorized');
    $body = json_encode(monitorEvent());

    expect($this->handler->handle($body, attempt: 4))->toBe(Outcome::Retry)
        ->and($this->handler->handle($body, attempt: 5))->toBe(Outcome::Dead)
        ->and($this->handler->lastError)->toBe('Telegram answered 401: Unauthorized')
        ->and(processed())->toBe(0);
});

it('sends a malformed message straight to the dead-letter queue', function (string $body) {
    expect($this->handler->handle($body, attempt: 1))->toBe(Outcome::Dead)
        ->and($this->channel->sent)->toBe([])
        ->and($this->handler->lastError)->not->toBeNull();
})->with([
    'not JSON' => ['{"event_id": '],
    'no event id' => ['{"event_type": "host.down"}'],
    'event id is not a uuid' => ['{"event_id": "42", "event_type": "host.down"}'],
    'a JSON string' => ['"hello"'],
]);
