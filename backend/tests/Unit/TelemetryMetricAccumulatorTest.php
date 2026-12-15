<?php

namespace Tests\Unit;

use App\Services\TelemetryMetricAccumulator;
use PHPUnit\Framework\TestCase;

class TelemetryMetricAccumulatorTest extends TestCase
{
    public function test_gauges_keep_weighted_statistics_and_ignore_null_values(): void
    {
        $metrics = [];
        TelemetryMetricAccumulator::gauge($metrics, 'temperature', 40);
        TelemetryMetricAccumulator::gauge($metrics, 'temperature', null);
        TelemetryMetricAccumulator::gauge($metrics, 'temperature', '50.5');

        self::assertSame(2, $metrics['temperature']['count']);
        self::assertSame(40.0, $metrics['temperature']['min']);
        self::assertSame(50.5, $metrics['temperature']['max']);
        self::assertSame(90.5, $metrics['temperature']['sum']);
    }

    public function test_counter_deltas_detect_resets_and_merge_across_buckets(): void
    {
        $firstBucket = [];
        TelemetryMetricAccumulator::counter($firstBucket, 'rx', 100);
        TelemetryMetricAccumulator::counter($firstBucket, 'rx', 125);
        TelemetryMetricAccumulator::counter($firstBucket, 'rx', 5);
        self::assertSame(1, $firstBucket['rx']['resets']);
        self::assertSame(25.0, $firstBucket['rx']['delta']);

        $secondBucket = [];
        TelemetryMetricAccumulator::counter($secondBucket, 'rx', 8);
        TelemetryMetricAccumulator::counter($secondBucket, 'rx', 18);
        TelemetryMetricAccumulator::merge($firstBucket, $secondBucket);
        self::assertSame(1, $firstBucket['rx']['resets']);
        self::assertSame(38.0, $firstBucket['rx']['delta']);
        self::assertSame(18.0, $firstBucket['rx']['last']);
    }

    public function test_rollup_merge_preserves_weighted_average_and_extrema(): void
    {
        $target = [];
        TelemetryMetricAccumulator::merge($target, ['cpu' => ['count' => 4, 'min' => 10.0, 'max' => 40.0, 'sum' => 100.0]]);
        TelemetryMetricAccumulator::merge($target, ['cpu' => ['count' => 2, 'min' => 5.0, 'max' => 25.0, 'sum' => 30.0]]);

        self::assertSame(6, $target['cpu']['count']);
        self::assertSame(5.0, $target['cpu']['min']);
        self::assertSame(40.0, $target['cpu']['max']);
        self::assertSame(130.0, $target['cpu']['sum']);
        self::assertEqualsWithDelta(130 / 6, $target['cpu']['sum'] / $target['cpu']['count'], 0.00001);
    }
}
