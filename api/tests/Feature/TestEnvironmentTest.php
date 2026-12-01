<?php

// The dev container carries real environment variables (DB_DATABASE=monitor,
// CACHE_STORE=redis, ...). These tests prove that phpunit.xml overrides them,
// so a test run can never touch development data.

it('runs in the testing environment', function () {
    expect(app()->environment())->toBe('testing');
});

it('uses the dedicated test database', function () {
    expect(config('database.default'))->toBe('pgsql')
        ->and(config('database.connections.pgsql.database'))->toBe('monitor_test');
});

it('keeps cache, queue and sessions in memory', function () {
    expect(config('cache.default'))->toBe('array')
        ->and(config('queue.default'))->toBe('sync')
        ->and(config('session.driver'))->toBe('array');
});
