<?php

namespace App\Services;

use Carbon\CarbonImmutable;

class StorageTrendCalculator
{
    private const MINIMUM_INTERVAL_SECONDS = 23 * 3600;

    public function isFreshSample(?object $sample, CarbonImmutable $now): bool
    {
        if ($sample === null || $sample->sampled_at === null || $sample->ai_disk_free_bytes === null) {
            return false;
        }

        $ageMicroseconds = $now->getPreciseTimestamp(6)
            - CarbonImmutable::parse($sample->sampled_at, 'UTC')->getPreciseTimestamp(6);

        return $ageMicroseconds >= -5_000_000 && $ageMicroseconds <= 30_000_000;
    }

    public function diskConsumptionBytesPerDay(?object $older, ?object $latest): ?int
    {
        if ($older === null || $latest === null
            || $older->sampled_at === null || $latest->sampled_at === null
            || $older->ai_disk_free_bytes === null || $latest->ai_disk_free_bytes === null) {
            return null;
        }

        $start = CarbonImmutable::parse($older->sampled_at, 'UTC');
        $end = CarbonImmutable::parse($latest->sampled_at, 'UTC');
        $microseconds = $end->getPreciseTimestamp(6) - $start->getPreciseTimestamp(6);
        $consumedBytes = (int) $older->ai_disk_free_bytes - (int) $latest->ai_disk_free_bytes;

        if ($microseconds < self::MINIMUM_INTERVAL_SECONDS * 1_000_000 || $consumedBytes <= 0) {
            return null;
        }

        return (int) round($consumedBytes * 86400 * 1_000_000 / $microseconds);
    }

    public function daysUntilReserve(?int $freeBytes, ?int $consumptionBytesPerDay, int $reserveBytes): ?float
    {
        if ($freeBytes === null || $consumptionBytesPerDay === null || $consumptionBytesPerDay <= 0) {
            return null;
        }

        return round(max(0, $freeBytes - $reserveBytes) / $consumptionBytesPerDay, 1);
    }
}
