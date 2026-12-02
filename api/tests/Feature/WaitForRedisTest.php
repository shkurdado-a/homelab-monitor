<?php

use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Sleep;

it('returns at once when Redis is there', function () {
    Sleep::fake();

    $this->artisan('redis:wait')->assertSuccessful();

    Sleep::assertNeverSlept();
});

it('keeps trying, then gives up with an error', function () {
    Sleep::fake();
    config(['database.redis.default.host' => 'no-such-host.invalid', 'database.redis.default.timeout' => 1]);
    Redis::purge();
    $this->travelTo(now());
    Sleep::whenFakingSleep(fn ($duration) => $this->travel((int) $duration->totalSeconds)->seconds());

    $this->artisan('redis:wait', ['--timeout' => 3])
        ->expectsOutputToContain('Redis is still unreachable')
        ->assertFailed();

    Sleep::assertSleptTimes(3);
    Redis::purge();
});
