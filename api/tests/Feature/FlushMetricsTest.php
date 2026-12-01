<?php

use App\ClickHouse\ClickHouseException;
use App\ClickHouse\Client;
use App\Jobs\FlushMetrics;
use App\Support\MetricBuffer;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    flushTestRedis();
    resetTestClickHouse();
    $this->buffer = app(MetricBuffer::class);
});

/** @return list<array{ts: string, host: string, metric: string, target: string, value: float, labels: array<string, string>}> */
function metricRows(int $count, string $metric = 'cpu.usage_pct'): array
{
    return array_map(fn (int $i) => [
        'ts' => now()->utc()->startOfMinute()->addSeconds($i % 60)->format('Y-m-d H:i:s.v'),
        'host' => 'pi',
        'metric' => $metric,
        'target' => '',
        'value' => (float) $i,
        'labels' => [],
    ], range(1, $count));
}

function flushMetrics(): int
{
    return flushNow();
}

function storedRows(): int
{
    return (int) app(Client::class)->select('SELECT count() AS n FROM metrics')[0]['n'];
}

it('moves buffered rows to ClickHouse and empties the buffer', function () {
    $this->buffer->push(metricRows(3));
    $this->buffer->push([[
        'ts' => now()->utc()->format('Y-m-d H:i:s.v'), 'host' => 'pi', 'metric' => 'container.mem_mb',
        'target' => 'homeassistant', 'value' => 820.0, 'labels' => ['container' => 'homeassistant', 'project' => 'smarthome'],
    ]]);

    expect(flushMetrics())->toBe(4)
        ->and($this->buffer->length())->toBe(0)
        ->and($this->buffer->inFlight())->toBe(0)
        ->and(storedRows())->toBe(4);

    $row = app(Client::class)->select("SELECT target, value, labels['project'] AS project FROM metrics WHERE metric = 'container.mem_mb'")[0];
    expect($row)->toBe(['target' => 'homeassistant', 'value' => 820, 'project' => 'smarthome']);
});

it('feeds the per-minute aggregate through the materialized view', function () {
    $this->buffer->push(metricRows(4)); // values 1, 2, 3, 4 within one minute

    flushMetrics();

    $row = app(Client::class)->select(
        "SELECT avgMerge(avg_state) AS avg, maxMerge(max_state) AS max FROM metrics_1m WHERE host = 'pi' GROUP BY minute"
    )[0];
    expect($row)->toBe(['avg' => 2.5, 'max' => 4]);
});

it('does nothing when the buffer is empty', function () {
    Http::fake();

    expect(flushMetrics())->toBe(0);
    Http::assertNothingSent();
});

it('takes rows in batches and leaves the rest for the next batch', function () {
    $this->buffer->push(metricRows(5));

    $first = $this->buffer->take(2);

    expect($first)->toHaveCount(2)
        ->and(json_decode($first[0], true)['value'])->toBe(1.0)
        ->and($this->buffer->length())->toBe(3)
        ->and($this->buffer->inFlight())->toBe(2);
});

it('keeps the batch when ClickHouse is down and writes it on the next run', function () {
    $this->buffer->push(metricRows(3));

    Http::fake(['*' => Http::response('Code: 241. DB::Exception: Memory limit exceeded', 500)]);
    expect(fn () => flushMetrics())->toThrow(ClickHouseException::class, 'Memory limit exceeded');

    // Nothing lost: the batch waits in the in-flight list.
    expect($this->buffer->length())->toBe(0)
        ->and($this->buffer->inFlight())->toBe(3);

    // Meanwhile agents keep reporting.
    $this->buffer->push(metricRows(2, 'mem.used_pct'));

    restoreRealHttp();
    expect(flushMetrics())->toBe(5)
        ->and($this->buffer->inFlight())->toBe(0)
        ->and(storedRows())->toBe(5);
});

it('does not double the data when a stored batch is replayed after a lost answer', function () {
    $this->buffer->push(metricRows(3));
    $batch = $this->buffer->take(FlushMetrics::BATCH_SIZE);

    // ClickHouse stored the batch, but the process died before acknowledging.
    app(Client::class)->insertJsonRows('metrics', $batch);

    expect(flushMetrics())->toBe(3)
        ->and(storedRows())->toBe(3);
});

it('copies a batch larger than the Lua unpack limit', function () {
    $this->buffer->push(metricRows(9000));

    expect($this->buffer->take(FlushMetrics::BATCH_SIZE))->toHaveCount(9000)
        ->and($this->buffer->inFlight())->toBe(9000);
});
