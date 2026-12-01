<?php

use App\Models\OutboxEvent;
use App\Outbox\OutboxRelay;
use App\Outbox\Publisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakePublisher;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->publisher = new FakePublisher;
    $this->app->instance(Publisher::class, $this->publisher);
    $this->relay = app(OutboxRelay::class);
});

it('publishes pending events in creation order and marks them published', function () {
    $this->freezeSecond();
    $second = OutboxEvent::factory()->create(['created_at' => now()->subSeconds(10)]);
    $first = OutboxEvent::factory()->create(['created_at' => now()->subSeconds(20)]);
    $done = OutboxEvent::factory()->create(['published_at' => now()->subMinute()]);

    $result = $this->relay->runOnce();

    expect($result)->toBe(['picked' => 2, 'failed' => 0])
        ->and($this->publisher->published())->toBe([$first->id, $second->id])
        ->and($first->refresh()->published_at->equalTo(now()))->toBeTrue()
        ->and($second->refresh()->published_at)->not->toBeNull()
        ->and($done->refresh()->published_at->equalTo(now()->subMinute()))->toBeTrue();
});

it('does nothing when the outbox is empty', function () {
    expect($this->relay->runOnce())->toBe(['picked' => 0, 'failed' => 0])
        ->and($this->publisher->batches)->toBe([]);
});

it('never publishes an event twice', function () {
    OutboxEvent::factory()->count(3)->create();

    $this->relay->runOnce();
    $this->relay->runOnce();

    expect($this->publisher->published())->toHaveCount(3);
});

it('respects the batch size', function () {
    OutboxEvent::factory()->count(5)->create();

    expect($this->relay->runOnce(batchSize: 2)['picked'])->toBe(2)
        ->and(OutboxEvent::query()->unpublished()->count())->toBe(3);
});

it('keeps a failed event unpublished, counts the attempt and backs off', function () {
    $this->freezeSecond();
    $event = OutboxEvent::factory()->create();
    $this->publisher->answerWith(fn () => 'connection refused');

    $result = $this->relay->runOnce();

    $event->refresh();
    expect($result)->toBe(['picked' => 1, 'failed' => 1])
        ->and($event->published_at)->toBeNull()
        ->and($event->attempts)->toBe(1)
        ->and($event->last_error)->toBe('connection refused')
        ->and($event->available_at->equalTo(now()->addSeconds(2)))->toBeTrue();

    // Not eligible until the delay has passed.
    expect($this->relay->runOnce()['picked'])->toBe(0);
});

it('retries a failed event after its delay and clears the error on success', function () {
    $event = OutboxEvent::factory()->create();
    $this->publisher->answerWith(fn () => 'broker is down');
    $this->relay->runOnce();

    $this->travel(3)->seconds();
    $this->publisher->answerWith(fn () => null);
    $this->relay->runOnce();

    $event->refresh();
    expect($event->published_at)->not->toBeNull()
        ->and($event->attempts)->toBe(1)
        ->and($event->last_error)->toBeNull()
        ->and($this->publisher->published())->toBe([$event->id, $event->id]);
});

it('caps the retry delay at five minutes', function () {
    $this->freezeSecond();
    $event = OutboxEvent::factory()->create(['attempts' => 20]);
    $this->publisher->answerWith(fn () => 'still down');

    $this->relay->runOnce();

    expect($event->refresh()->available_at->equalTo(now()->addSeconds(300)))->toBeTrue();
});

it('lets healthy events through when one event in the batch is unroutable', function () {
    $good = OutboxEvent::factory()->create(['created_at' => now()->subSeconds(2)]);
    $bad = OutboxEvent::factory()->create(['event_type' => 'unknown.type', 'created_at' => now()->subSecond()]);
    $this->publisher->answerWith(fn (OutboxEvent $e) => $e->event_type === 'unknown.type' ? 'unroutable: NO_ROUTE' : null);

    $result = $this->relay->runOnce();

    expect($result)->toBe(['picked' => 2, 'failed' => 1])
        ->and($good->refresh()->published_at)->not->toBeNull()
        ->and($bad->refresh()->published_at)->toBeNull()
        ->and($bad->attempts)->toBe(1);
});

it('drains the outbox and exits when run with --once', function () {
    OutboxEvent::factory()->count(5)->create();

    $this->artisan('outbox:relay', ['--once' => true, '--batch' => 2])->assertSuccessful();

    expect(OutboxEvent::query()->unpublished()->count())->toBe(0)
        ->and($this->publisher->batches)->toHaveCount(3);
});
