<?php

namespace App\Http\Controllers;

use App\Services\StorageTrendCalculator;
use App\Services\TelemetryRetentionPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class DatabaseStorageController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        if ($request->user()?->role !== 'admin') {
            return response()->json(['success' => false, 'error' => 'Требуются права администратора.'], 403);
        }

        $retention = app(TelemetryRetentionPolicy::class)->current();
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return response()->json([
                'success' => true,
                'availability' => 'unsupported_driver',
                'reason' => 'Размер схемы и история роста доступны только при подключении MariaDB/MySQL.',
                'data' => ['schema' => null, 'totals' => null, 'tables' => [], 'history' => [], 'retention' => $retention],
            ]);
        }

        try {
            $schema = DB::connection()->getDatabaseName();
            $totals = DB::selectOne(
                'SELECT COALESCE(SUM(DATA_LENGTH), 0) AS data_bytes,
                        COALESCE(SUM(INDEX_LENGTH), 0) AS index_bytes,
                        COALESCE(SUM(TABLE_ROWS), 0) AS estimated_rows, COUNT(*) AS table_count
                   FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?',
                [$schema],
            );
            $tables = DB::select(
                'SELECT TABLE_NAME AS table_name, COALESCE(TABLE_ROWS, 0) AS estimated_rows,
                        COALESCE(DATA_LENGTH, 0) AS data_bytes, COALESCE(INDEX_LENGTH, 0) AS index_bytes
                   FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?
                  ORDER BY (COALESCE(DATA_LENGTH, 0) + COALESCE(INDEX_LENGTH, 0)) DESC LIMIT 100',
                [$schema],
            );
            $latest = DB::table('database_size_samples')->orderByDesc('sampled_at')->first();
            $history = DB::table('database_size_samples')->where('sampled_at', '>=', now('UTC')->subDays(30))
                ->orderBy('sampled_at')->limit(3000)->get([
                    'sampled_at', 'data_bytes', 'index_bytes', 'estimated_row_count', 'table_count', 'ai_disk_free_bytes',
                ]);
            $older = $latest === null ? null : DB::table('database_size_samples')
                ->where('sampled_at', '<=', CarbonImmutable::parse($latest->sampled_at, 'UTC')->subDay())
                ->orderByDesc('sampled_at')->first(['sampled_at', 'data_bytes', 'index_bytes']);
            $sampleAge = $latest === null ? null : max(0, CarbonImmutable::parse($latest->sampled_at, 'UTC')->diffInSeconds(now('UTC')));
            $trendCalculator = app(StorageTrendCalculator::class);
            $currentDiskSample = null;
            $olderDiskSample = null;
            if ($latest !== null) {
                $diskNow = CarbonImmutable::now('UTC');
                $diskCandidate = DB::table('system_samples')->where('server_id', $latest->server_id)
                    ->whereNotNull('ai_disk_free_bytes')->orderByDesc('sampled_at')
                    ->first(['sampled_at', 'ai_disk_free_bytes']);
                if ($trendCalculator->isFreshSample($diskCandidate, $diskNow)) {
                    $currentDiskSample = $diskCandidate;
                }
                if ($currentDiskSample !== null) {
                    $forecastStart = CarbonImmutable::parse($currentDiskSample->sampled_at, 'UTC')->subHours(23);
                    $olderDiskSample = DB::table('system_samples')->where('server_id', $latest->server_id)
                        ->where('sampled_at', '<=', $forecastStart)
                        ->whereNotNull('ai_disk_free_bytes')->orderByDesc('sampled_at')
                        ->first(['sampled_at', 'ai_disk_free_bytes']);
                }
            }
            $growthPerDay = $this->growthPerDay($older, $latest);
            $reserveBytes = (int) config('telemetry.disk_floor_bytes', 32_212_254_720);
            $diskConsumptionPerDay = $trendCalculator->diskConsumptionBytesPerDay($olderDiskSample, $currentDiskSample);
            $currentFreeBytes = $currentDiskSample === null ? null : (int) $currentDiskSample->ai_disk_free_bytes;
            $daysUntilReserve = $trendCalculator->daysUntilReserve($currentFreeBytes, $diskConsumptionPerDay, $reserveBytes);
            $oldestTelemetry = $latest === null ? null : DB::table('system_samples')->where('server_id', $latest->server_id)->min('sampled_at');
            $newestTelemetry = $latest === null ? null : DB::table('system_samples')->where('server_id', $latest->server_id)->max('sampled_at');

            return response()->json([
                'success' => true,
                'availability' => 'available',
                'data' => [
                    'schema' => $schema,
                    'totals' => [
                        'data_bytes' => (int) ($totals->data_bytes ?? 0),
                        'index_bytes' => (int) ($totals->index_bytes ?? 0),
                        'estimated_rows' => (int) ($totals->estimated_rows ?? 0),
                        'table_count' => (int) ($totals->table_count ?? 0),
                    ],
                    'tables' => array_map(static fn (object $table): array => [
                        'name' => (string) $table->table_name,
                        'estimated_rows' => (int) $table->estimated_rows,
                        'data_bytes' => (int) $table->data_bytes,
                        'index_bytes' => (int) $table->index_bytes,
                        'total_bytes' => (int) $table->data_bytes + (int) $table->index_bytes,
                    ], $tables),
                    'sample' => $latest ? [
                        'sampled_at' => self::iso($latest->sampled_at),
                        'age_seconds' => $sampleAge,
                        'data_bytes' => (int) $latest->data_bytes,
                        'index_bytes' => (int) $latest->index_bytes,
                        'estimated_rows' => (int) $latest->estimated_row_count,
                        'table_count' => (int) $latest->table_count,
                    ] : null,
                    'history' => $history->map(static fn (object $row): array => [
                        'sampled_at' => self::iso($row->sampled_at),
                        'data_bytes' => (int) $row->data_bytes,
                        'index_bytes' => (int) $row->index_bytes,
                        'total_bytes' => (int) $row->data_bytes + (int) $row->index_bytes,
                        'estimated_rows' => (int) $row->estimated_row_count,
                        'ai_disk_free_bytes' => $row->ai_disk_free_bytes === null ? null : (int) $row->ai_disk_free_bytes,
                    ])->all(),
                    'oldest_telemetry_at' => self::iso($oldestTelemetry),
                    'newest_telemetry_at' => self::iso($newestTelemetry),
                    'growth_bytes_per_day' => $growthPerDay,
                    'disk_consumption_bytes_per_day' => $diskConsumptionPerDay,
                    'disk_forecast_from' => $diskConsumptionPerDay === null ? null : self::iso($olderDiskSample->sampled_at),
                    'disk_forecast_to' => $diskConsumptionPerDay === null ? null : self::iso($currentDiskSample->sampled_at),
                    'disk_free_bytes' => $currentFreeBytes,
                    'disk_reserve_bytes' => $reserveBytes,
                    'days_until_reserve' => $daysUntilReserve,
                    'row_estimate_note' => 'Количество строк из information_schema для InnoDB является оценкой, не COUNT(*). Размеры таблиц и индексов относятся к выбранной схеме MariaDB.',
                    'retention' => $retention,
                ],
            ]);
        } catch (Throwable) {
            return response()->json([
                'success' => true,
                'availability' => 'metadata_unavailable',
                'reason' => 'MariaDB не предоставила безопасную метаинформацию о размере схемы.',
                'data' => ['schema' => null, 'totals' => null, 'tables' => [], 'history' => [], 'retention' => $retention],
            ]);
        }
    }

    public function updateRetention(Request $request): JsonResponse
    {
        if ($request->user()?->role !== 'admin') {
            return response()->json(['success' => false, 'error' => 'Требуются права администратора.'], 403);
        }

        $validated = $request->validate([
            'raw_days' => ['required', 'integer', 'between:7,30'],
            'model_sample_days' => ['required', 'integer', 'between:7,30'],
            'process_days' => ['required', 'integer', 'between:90,3650'],
            'model_event_days' => ['required', 'integer', 'between:90,3650'],
            'journal_days' => ['required', 'integer', 'between:90,3650'],
            'request_days' => ['sometimes', 'integer', 'between:90,3650'],
            'incident_days' => ['required', 'integer', 'between:90,3650'],
            'storage_sample_days' => ['required', 'integer', 'between:365,3650'],
            'rollup_days' => ['required', 'array:60,900,3600,86400'],
            'rollup_days.60' => ['required', 'integer', 'between:30,365'],
            'rollup_days.900' => ['required', 'integer', 'between:90,1095'],
            'rollup_days.3600' => ['required', 'integer', 'between:365,3650'],
            'rollup_days.86400' => ['required', 'integer', 'between:365,3650'],
        ]);
        foreach (['60', '900', '3600', '86400'] as $tier) {
            $validated['rollup_days'][$tier] = (int) $validated['rollup_days'][$tier];
        }
        $validated['request_days'] ??= app(TelemetryRetentionPolicy::class)->current()['request_days'];
        $policy = app(TelemetryRetentionPolicy::class)->save($validated);

        return response()->json(['success' => true, 'data' => $policy]);
    }

    private function growthPerDay(?object $older, ?object $latest): ?int
    {
        if ($older === null || $latest === null) {
            return null;
        }
        $start = CarbonImmutable::parse($older->sampled_at, 'UTC');
        $end = CarbonImmutable::parse($latest->sampled_at, 'UTC');
        $seconds = $end->getTimestamp() - $start->getTimestamp();
        if ($seconds < 23 * 3600) {
            return null;
        }
        $oldSize = (int) $older->data_bytes + (int) $older->index_bytes;
        $newSize = (int) $latest->data_bytes + (int) $latest->index_bytes;

        return (int) round(($newSize - $oldSize) * 86400 / $seconds);
    }

    private static function iso(?string $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value, 'UTC')->toIso8601String();
    }
}
