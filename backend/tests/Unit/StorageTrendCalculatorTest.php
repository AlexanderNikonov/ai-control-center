<?php

namespace Tests\Unit;

use App\Services\StorageTrendCalculator;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StorageTrendCalculatorTest extends TestCase
{
    public function test_current_disk_sample_freshness_allows_only_small_clock_skew_and_30_seconds_age(): void
    {
        $calculator = new StorageTrendCalculator;
        $now = CarbonImmutable::parse('2026-12-13 12:00:00', 'UTC');

        self::assertTrue($calculator->isFreshSample((object) ['sampled_at' => '2026-12-13 11:59:30', 'ai_disk_free_bytes' => 80_000], $now));
        self::assertTrue($calculator->isFreshSample((object) ['sampled_at' => '2026-12-13 12:00:05', 'ai_disk_free_bytes' => 80_000], $now));
        self::assertFalse($calculator->isFreshSample((object) ['sampled_at' => '2026-12-13 11:59:29', 'ai_disk_free_bytes' => 80_000], $now));
        self::assertFalse($calculator->isFreshSample((object) ['sampled_at' => '2026-12-13 12:00:06', 'ai_disk_free_bytes' => 80_000], $now));
        self::assertFalse($calculator->isFreshSample((object) ['sampled_at' => '2026-12-13 11:59:29.999999', 'ai_disk_free_bytes' => 80_000], $now));
        self::assertFalse($calculator->isFreshSample((object) ['sampled_at' => '2026-12-13 12:00:05.000001', 'ai_disk_free_bytes' => 80_000], $now));
        self::assertFalse($calculator->isFreshSample((object) ['sampled_at' => '2026-12-13 12:00:00', 'ai_disk_free_bytes' => null], $now));
    }

    public function test_it_normalizes_measured_free_space_decline_to_a_daily_rate(): void
    {
        $calculator = new StorageTrendCalculator;
        $older = (object) ['sampled_at' => '2026-12-12 00:00:00', 'ai_disk_free_bytes' => 80_000_000_000];
        $latest = (object) ['sampled_at' => '2026-12-13 00:00:00', 'ai_disk_free_bytes' => 78_000_000_000];

        self::assertSame(2_000_000_000, $calculator->diskConsumptionBytesPerDay($older, $latest));
    }

    public function test_minimum_observation_window_is_enforced_at_microsecond_precision(): void
    {
        $calculator = new StorageTrendCalculator;
        $older = (object) ['sampled_at' => '2026-12-12 00:00:00.000000', 'ai_disk_free_bytes' => 80_000];

        self::assertNull($calculator->diskConsumptionBytesPerDay(
            $older,
            (object) ['sampled_at' => '2026-12-12 22:59:59.999999', 'ai_disk_free_bytes' => 79_000],
        ));
        self::assertSame(1043, $calculator->diskConsumptionBytesPerDay(
            $older,
            (object) ['sampled_at' => '2026-12-12 23:00:00.000000', 'ai_disk_free_bytes' => 79_000],
        ));
    }

    #[DataProvider('unusableTrends')]
    public function test_it_does_not_infer_a_disk_forecast_from_unusable_history(?object $older, ?object $latest): void
    {
        self::assertNull((new StorageTrendCalculator)->diskConsumptionBytesPerDay($older, $latest));
    }

    public static function unusableTrends(): array
    {
        return [
            'missing current snapshot' => [(object) ['sampled_at' => '2026-12-12 00:00:00', 'ai_disk_free_bytes' => 80_000], null],
            'short observation window' => [
                (object) ['sampled_at' => '2026-12-12 00:00:00', 'ai_disk_free_bytes' => 80_000],
                (object) ['sampled_at' => '2026-12-12 22:59:59', 'ai_disk_free_bytes' => 79_000],
            ],
            'stable free space' => [
                (object) ['sampled_at' => '2026-12-12 00:00:00', 'ai_disk_free_bytes' => 80_000],
                (object) ['sampled_at' => '2026-12-13 00:00:00', 'ai_disk_free_bytes' => 80_000],
            ],
            'free space increased' => [
                (object) ['sampled_at' => '2026-12-12 00:00:00', 'ai_disk_free_bytes' => 80_000],
                (object) ['sampled_at' => '2026-12-13 00:00:00', 'ai_disk_free_bytes' => 81_000],
            ],
            'missing metric' => [
                (object) ['sampled_at' => '2026-12-12 00:00:00', 'ai_disk_free_bytes' => null],
                (object) ['sampled_at' => '2026-12-13 00:00:00', 'ai_disk_free_bytes' => 79_000],
            ],
        ];
    }

    public function test_reserve_forecast_uses_only_measured_disk_consumption(): void
    {
        $calculator = new StorageTrendCalculator;
        self::assertSame(10.0, $calculator->daysUntilReserve(50_000, 2_000, 30_000));
        self::assertSame(0.0, $calculator->daysUntilReserve(20_000, 2_000, 30_000));
        self::assertNull($calculator->daysUntilReserve(50_000, null, 30_000));
    }
}
