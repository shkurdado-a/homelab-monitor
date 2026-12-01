<?php

namespace App\Http\Controllers\Api\V1;

use App\ClickHouse\MetricsRepository;
use App\Http\Controllers\Controller;
use App\Models\Host;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HostMetricsController extends Controller
{
    /** A chart does not get sharper with more points than pixels. */
    private const int MAX_POINTS = 720;

    /** Bucket sizes a chart axis can label sensibly. */
    private const array STEPS = [60, 120, 300, 600, 900, 1800, 3600, 7200, 21600, 86400];

    public function __invoke(Request $request, Host $host, MetricsRepository $metrics): JsonResponse
    {
        $validated = $request->validate([
            'metric' => ['required', 'string', 'max:100', 'regex:/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)*$/'],
            'target' => ['sometimes', 'string', 'max:255'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after:from'],
        ]);

        $to = isset($validated['to']) ? CarbonImmutable::parse($validated['to']) : CarbonImmutable::now();
        $from = isset($validated['from']) ? CarbonImmutable::parse($validated['from']) : $to->subHour();
        $step = $this->step($from, $to);

        return response()->json(['data' => [
            'host' => $host->name,
            'metric' => $validated['metric'],
            'from' => $from->utc()->toIso8601ZuluString(),
            'to' => $to->utc()->toIso8601ZuluString(),
            'step_sec' => $step,
            'series' => collect($metrics->series($host->name, $validated['metric'], $from, $to, $step, $validated['target'] ?? null))
                ->map(fn (array $points, string $target) => ['target' => $target, 'points' => $points])
                ->values(),
        ]]);
    }

    /**
     * The smallest step that keeps the series under MAX_POINTS: one minute
     * for an hour, two for a day, fifteen for a week (10 080 one-minute
     * points would be 14 times more than a chart can show).
     */
    private function step(CarbonImmutable $from, CarbonImmutable $to): int
    {
        $seconds = max(1, $to->getTimestamp() - $from->getTimestamp());

        foreach (self::STEPS as $step) {
            if ($seconds / $step <= self::MAX_POINTS) {
                return $step;
            }
        }

        return self::STEPS[array_key_last(self::STEPS)];
    }
}
