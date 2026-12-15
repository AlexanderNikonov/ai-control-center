<?php

namespace App\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EnergyController extends Controller
{
    private const SAMPLE_INTERVAL_SECONDS = 5;

    private const RAW_HISTORY_MAX_SECONDS = 24 * 3600;

    private const ACTIVITY_ATTRIBUTION_MAX_SECONDS = 7 * 86400;

    public function settings(): JsonResponse
    {
        $settings = DB::table('settings')->whereIn('key', ['energy_tariff_per_kwh', 'energy_currency'])->pluck('value', 'key');

        return response()->json(['success' => true, 'data' => [
            'tariff_per_kwh' => isset($settings['energy_tariff_per_kwh']) ? json_decode($settings['energy_tariff_per_kwh'], true) : null,
            'currency' => isset($settings['energy_currency']) ? json_decode($settings['energy_currency'], true) : 'RUB',
        ]]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        if ($request->user()?->role !== 'admin') {
            return response()->json(['success' => false, 'error' => 'Требуются права администратора.'], 403);
        }

        $validated = $request->validate([
            'tariff_per_kwh' => ['required', 'numeric', 'min:0', 'max:1000'],
            'currency' => ['required', 'in:RUB,USD,EUR,CNY'],
        ]);
        $now = now();
        DB::transaction(function () use ($validated, $now): void {
            foreach ([
                'energy_tariff_per_kwh' => (float) $validated['tariff_per_kwh'],
                'energy_currency' => $validated['currency'],
            ] as $key => $value) {
                DB::table('settings')->updateOrInsert(['key' => $key], [
                    'value' => json_encode($value, JSON_THROW_ON_ERROR), 'updated_at' => $now,
                ] + (DB::table('settings')->where('key', $key)->exists() ? [] : ['created_at' => $now]));
            }
        });

        return response()->json(['success' => true, 'data' => $this->settings()->getData(true)['data']]);
    }

    public function history(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:2000'],
        ]);
        $to = isset($validated['to']) ? CarbonImmutable::parse($validated['to'])->utc() : now('UTC');
        $from = isset($validated['from']) ? CarbonImmutable::parse($validated['from'])->utc() : $to->subHours(1);
        $duration = max(0, $to->getTimestamp() - $from->getTimestamp());
        $server = DB::table('telemetry_servers')->orderByDesc('last_seen_at')->first(['id']);
        if (! $server) {
            return $this->emptyResponse($from, $to, 'no_samples');
        }

        $inventory = DB::table('gpu_inventory')->where('server_id', $server->id)
            ->orderBy('gpu_index')->get(['gpu_uuid', 'gpu_index', 'name as gpu_name']);
        $usesRawSamples = $duration <= 3600;
        $activityAvailable = $duration <= self::ACTIVITY_ATTRIBUTION_MAX_SECONDS;
        $aggregated = $usesRawSamples
            ? $this->integrateRaw($server->id, $from, $to)
            : $this->integrateRollups($server->id, $from, $to, $duration, $activityAvailable);

        $byGpu = [];
        $timeline = [];
        foreach ($aggregated['buckets'] as $bucket) {
            $gpu = $bucket['gpu_uuid'];
            $byGpu[$gpu] ??= [
                'energy_wh' => 0.0, 'coverage_seconds' => 0.0, 'gap_seconds' => 0.0, 'sample_count' => 0,
                'llm_request_energy_wh' => 0.0, 'outside_attributed_llm_energy_wh' => 0.0,
                'llm_activity_coverage_seconds' => 0.0,
            ];
            $byGpu[$gpu]['energy_wh'] += $bucket['energy_wh'];
            $byGpu[$gpu]['coverage_seconds'] += $bucket['coverage_seconds'];
            $byGpu[$gpu]['gap_seconds'] += $bucket['gap_seconds'];
            $byGpu[$gpu]['sample_count'] += $bucket['sample_count'];
            $timeline[$bucket['bucket_at']][$gpu] = [
                'energy_wh' => $bucket['energy_wh'],
                'coverage_seconds' => $bucket['coverage_seconds'],
                'llm_request_energy_wh' => $bucket['llm_request_energy_wh'] ?? null,
                'outside_attributed_llm_energy_wh' => $bucket['outside_attributed_llm_energy_wh'] ?? null,
                'llm_activity_coverage_seconds' => $bucket['llm_activity_coverage_seconds'] ?? 0.0,
            ];
            if (($aggregated['activity_available'] ?? false) === true) {
                $byGpu[$gpu]['llm_request_energy_wh'] += (float) ($bucket['llm_request_energy_wh'] ?? 0.0);
                $byGpu[$gpu]['outside_attributed_llm_energy_wh'] += (float) ($bucket['outside_attributed_llm_energy_wh'] ?? 0.0);
                $byGpu[$gpu]['llm_activity_coverage_seconds'] += (float) ($bucket['llm_activity_coverage_seconds'] ?? 0.0);
            }
        }

        $activityAvailable = ($aggregated['activity_available'] ?? false) === true;

        $gpuRows = [];
        $totalWh = 0.0;
        $totalCoverage = 0.0;
        $totalGaps = 0.0;
        foreach ($inventory as $gpu) {
            $measure = $byGpu[$gpu->gpu_uuid] ?? [
                'energy_wh' => 0.0, 'coverage_seconds' => 0.0, 'gap_seconds' => 0.0, 'sample_count' => 0,
                'llm_request_energy_wh' => 0.0, 'outside_attributed_llm_energy_wh' => 0.0,
                'llm_activity_coverage_seconds' => 0.0,
            ];
            $energy = (float) $measure['energy_wh'];
            $coverage = min((float) $duration, (float) $measure['coverage_seconds']);
            $gap = max(0.0, $duration - $coverage);
            $totalWh += $energy;
            $totalCoverage += $coverage;
            $totalGaps += $gap;
            $gpuRows[] = [
                'gpu_uuid' => $gpu->gpu_uuid,
                'gpu_index' => (int) $gpu->gpu_index,
                'gpu_name' => $gpu->gpu_name,
                'energy_wh' => (int) $measure['sample_count'] > 0 ? round($energy, 6) : null,
                'coverage_seconds' => round($coverage, 3),
                'gap_seconds' => round($gap, 3),
                'sample_count' => (int) $measure['sample_count'],
                'average_measured_power_watts' => $coverage > 0 ? round($energy * 3600 / $coverage, 3) : null,
                'llm_request_energy_wh' => $activityAvailable && (float) $measure['llm_activity_coverage_seconds'] > 0 ? round((float) $measure['llm_request_energy_wh'], 6) : null,
                'outside_attributed_llm_energy_wh' => $activityAvailable && (float) $measure['llm_activity_coverage_seconds'] > 0 ? round((float) $measure['outside_attributed_llm_energy_wh'], 6) : null,
                'llm_activity_coverage_seconds' => $activityAvailable ? round((float) $measure['llm_activity_coverage_seconds'], 3) : null,
            ];
        }

        $timelineRows = [];
        foreach ($timeline as $at => $values) {
            $point = [
                'sampled_at' => $at, 'energy_wh' => 0.0, 'coverage_seconds' => 0.0,
                'llm_request_energy_wh' => 0.0, 'outside_attributed_llm_energy_wh' => 0.0,
                'llm_activity_coverage_seconds' => 0.0,
            ];
            $activityPointCount = 0;
            foreach ($inventory as $gpu) {
                $reading = $values[$gpu->gpu_uuid] ?? null;
                $point[$gpu->gpu_uuid] = $reading && $reading['coverage_seconds'] > 0 ? round($reading['energy_wh'], 6) : null;
                $point[$gpu->gpu_uuid.'_llm_request'] = $reading['llm_request_energy_wh'] ?? null;
                $point[$gpu->gpu_uuid.'_unattributed'] = $reading['outside_attributed_llm_energy_wh'] ?? null;
                if ($reading && $reading['coverage_seconds'] > 0) {
                    $point['energy_wh'] += (float) $reading['energy_wh'];
                    $point['coverage_seconds'] += (float) $reading['coverage_seconds'];
                }
                if ($reading && $reading['llm_request_energy_wh'] !== null) {
                    $point['llm_request_energy_wh'] += (float) $reading['llm_request_energy_wh'];
                    $point['outside_attributed_llm_energy_wh'] += (float) $reading['outside_attributed_llm_energy_wh'];
                    $point['llm_activity_coverage_seconds'] += (float) $reading['llm_activity_coverage_seconds'];
                    $activityPointCount++;
                }
            }
            $point['energy_wh'] = $point['coverage_seconds'] > 0 ? round($point['energy_wh'], 6) : null;
            $point['coverage_seconds'] = round($point['coverage_seconds'], 3);
            $point['llm_request_energy_wh'] = $activityPointCount > 0 ? round($point['llm_request_energy_wh'], 6) : null;
            $point['outside_attributed_llm_energy_wh'] = $activityPointCount > 0 ? round($point['outside_attributed_llm_energy_wh'], 6) : null;
            $point['llm_activity_coverage_seconds'] = $activityPointCount > 0 ? round($point['llm_activity_coverage_seconds'], 3) : null;
            $timelineRows[] = $point;
        }

        $llmEnergy = 0.0;
        $unattributedEnergy = 0.0;
        $activityCoverage = 0.0;
        foreach ($gpuRows as $gpuRow) {
            if ($gpuRow['llm_request_energy_wh'] !== null) {
                $llmEnergy += (float) $gpuRow['llm_request_energy_wh'];
                $unattributedEnergy += (float) $gpuRow['outside_attributed_llm_energy_wh'];
                $activityCoverage += (float) $gpuRow['llm_activity_coverage_seconds'];
            }
        }
        $outputTokens = $aggregated['measured_output_tokens'] ?? null;

        return response()->json([
            'success' => true,
            'data' => [
                'summary' => [
                    'gpu_energy_wh' => $totalCoverage > 0 ? round($totalWh, 6) : null,
                    'gpu_energy_kwh' => $totalCoverage > 0 ? round($totalWh / 1000, 9) : null,
                    'measured_coverage_seconds' => round($totalCoverage, 3),
                    'uncovered_seconds' => round($totalGaps, 3),
                    'coverage_percent' => $duration > 0 && $inventory->count() > 0 ? round($totalCoverage * 100 / ($duration * $inventory->count()), 3) : null,
                    'sample_count' => array_sum(array_column($gpuRows, 'sample_count')),
                    'average_measured_gpu_power_watts' => $totalCoverage > 0 ? round($totalWh * 3600 / $totalCoverage, 3) : null,
                    'llm_request_energy_wh' => $activityAvailable && $activityCoverage > 0 ? round($llmEnergy, 6) : null,
                    'outside_attributed_llm_energy_wh' => $activityAvailable && $activityCoverage > 0 ? round($unattributedEnergy, 6) : null,
                    'llm_activity_coverage_gpu_seconds' => $activityAvailable ? round($activityCoverage, 3) : null,
                    'measured_output_tokens' => $outputTokens,
                    'output_tokens_per_llm_gpu_wh' => $outputTokens !== null && $llmEnergy > 0 ? round($outputTokens / $llmEnergy, 3) : null,
                ],
                'gpus' => $gpuRows,
                'series' => $timelineRows,
            ],
            'meta' => [
                'from_utc' => $from->toIso8601String(),
                'to_utc' => $to->toIso8601String(),
                'resolution_seconds' => $usesRawSamples ? 60 : $this->rollupResolution($duration),
                'method' => $usesRawSamples ? 'trapezoid_between_measured_samples' : 'sample_weighted_rollup',
                'source_interval_seconds' => self::SAMPLE_INTERVAL_SECONDS,
                'power_scope' => 'gpu_only',
                'data_availability' => $totalCoverage > 0 ? 'measured_samples' : 'no_power_samples',
                'activity_attribution' => $activityAvailable
                    ? 'request_overlap_after_gpu_lease; outside_attributed_energy_is_not_idle'
                    : 'unavailable_beyond_on_demand_attribution_range',
                'activity_unavailable_reason' => $activityAvailable ? null : 'range_exceeds_on_demand_attribution_limit',
                'activity_max_range_seconds' => self::ACTIVITY_ATTRIBUTION_MAX_SECONDS,
                'activity_method' => ! $activityAvailable ? 'unavailable'
                    : ($usesRawSamples ? 'sample_interval_overlap' : 'measured_rollup_energy_prorated_by_request_overlap'),
                // The activity series is returned on the same minute buckets as
                // the energy series, even though its source samples arrive more
                // frequently. Report the plotted bucket cadence, not the source
                // polling cadence, so the chart does not mark every point as a gap.
                'activity_resolution_seconds' => $activityAvailable ? ($usesRawSamples ? 60 : $this->rollupResolution($duration)) : null,
            ],
        ]);
    }

    private function integrateRaw(string $serverId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        // Keep one cadence on either side so arbitrary range edges can use a
        // measured adjacent pair, then clip integration strictly to [from, to].
        $queryFrom = $from->subSeconds(self::SAMPLE_INTERVAL_SECONDS * 3);
        $queryTo = $to->addSeconds(self::SAMPLE_INTERVAL_SECONDS * 3);
        $rows = DB::table('gpu_samples')->where('server_id', $serverId)
            ->whereBetween('sampled_at', [$queryFrom->format('Y-m-d H:i:s.u'), $queryTo->format('Y-m-d H:i:s.u')])
            ->orderBy('gpu_uuid')->orderBy('sampled_at')->cursor(['gpu_uuid', 'sampled_at', 'power_usage_watts']);
        $previous = [];
        $buckets = [];
        $rangeStartMs = (float) $from->format('U.u') * 1000;
        $rangeEndMs = (float) $to->format('U.u') * 1000;
        $activityIntervals = $this->llmActivityIntervals($serverId, $from, $to);
        $activityCursors = [];
        $measuredOutputTokens = $this->measuredOutputTokens($serverId, $from, $to);
        foreach ($rows as $row) {
            $uuid = (string) $row->gpu_uuid;
            $power = is_numeric($row->power_usage_watts) ? (float) $row->power_usage_watts : null;
            $at = CarbonImmutable::parse($row->sampled_at, 'UTC');
            $atMs = (float) $at->format('U.u') * 1000;
            $prior = $previous[$uuid] ?? null;
            if ($power !== null && $prior !== null) {
                $elapsedMs = $atMs - $prior['at_ms'];
                $segmentStartMs = max($prior['at_ms'], $rangeStartMs);
                $segmentEndMs = min($atMs, $rangeEndMs);
                $segmentSeconds = max(0.0, ($segmentEndMs - $segmentStartMs) / 1000);
                if ($elapsedMs > 0 && $segmentSeconds > 0 && $elapsedMs <= 15_000) {
                    $startFraction = ($segmentStartMs - $prior['at_ms']) / $elapsedMs;
                    $endFraction = ($segmentEndMs - $prior['at_ms']) / $elapsedMs;
                    $deltaPower = $power - $prior['power'];
                    $segmentStartPower = $prior['power'] + $deltaPower * $startFraction;
                    $segmentEndPower = $prior['power'] + $deltaPower * $endFraction;
                    $energy = (($segmentStartPower + $segmentEndPower) / 2) * $segmentSeconds / 3600;
                    $activityCursor = $activityCursors[$uuid] ?? 0;
                    $activeSeconds = $this->overlapSeconds($segmentStartMs, $segmentEndMs, $activityIntervals, $activityCursor);
                    $activityCursors[$uuid] = $activityCursor;
                    $activeEnergy = $energy * $activeSeconds / $segmentSeconds;
                    $this->addBucketAtMilliseconds($buckets, $uuid, $segmentEndMs, $energy, $segmentSeconds, 0, 1,
                        $activeEnergy, $energy - $activeEnergy, $segmentSeconds);
                } elseif ($elapsedMs > 15_000 && $segmentSeconds > 0) {
                    $this->addBucketAtMilliseconds($buckets, $uuid, $segmentEndMs, 0.0, 0, $segmentSeconds, 0);
                }
            }
            $previous[$uuid] = $power === null ? null : ['at_ms' => $atMs, 'power' => $power];
        }

        return ['buckets' => array_values($buckets), 'activity_available' => true, 'measured_output_tokens' => $measuredOutputTokens];
    }

    private function integrateRollups(string $serverId, CarbonImmutable $from, CarbonImmutable $to, int $duration, bool $attributeActivity = false): array
    {
        $seconds = $this->rollupResolution($duration);
        $startTimestamp = (int) ceil($from->getTimestamp() / $seconds) * $seconds;
        $endTimestamp = (int) floor($to->getTimestamp() / $seconds) * $seconds - $seconds;
        if ($endTimestamp < $startTimestamp) {
            return [
                'buckets' => [],
                'activity_available' => $attributeActivity,
                'measured_output_tokens' => $attributeActivity ? $this->measuredOutputTokens($serverId, $from, $to) : null,
            ];
        }
        $start = CarbonImmutable::createFromTimestampUTC($startTimestamp);
        $end = CarbonImmutable::createFromTimestampUTC($endTimestamp);
        $rows = DB::table('telemetry_rollups')->where('server_id', $serverId)->where('source', 'gpu')
            ->where('bucket_seconds', $seconds)->whereBetween('bucket_at', [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')])
            ->orderBy('bucket_at')->orderBy('entity_id')->get(['entity_id', 'bucket_at', 'sample_count', 'metrics']);
        $buckets = [];
        $activityIntervals = $attributeActivity ? $this->llmActivityIntervals($serverId, $from, $to) : [];
        $activityCursors = [];
        foreach ($rows as $row) {
            $metrics = json_decode((string) $row->metrics, true) ?: [];
            $power = $metrics['power_usage_watts'] ?? null;
            $count = (int) ($power['count'] ?? 0);
            if ($count <= 0 || ! is_numeric($power['sum'] ?? null)) {
                continue;
            }
            $sampleWh = (float) $power['sum'] * self::SAMPLE_INTERVAL_SECONDS / 3600;
            $coverage = min($seconds, $count * self::SAMPLE_INTERVAL_SECONDS);
            $bucketAt = CarbonImmutable::parse($row->bucket_at, 'UTC');
            $llmEnergy = null;
            $outsideEnergy = null;
            $activityCoverage = 0.0;
            if ($attributeActivity && $coverage >= $seconds * 0.9) {
                $uuid = (string) $row->entity_id;
                $cursor = $activityCursors[$uuid] ?? 0;
                $bucketStartMs = (float) $bucketAt->format('U.u') * 1000;
                $activeSeconds = $this->overlapSeconds($bucketStartMs, $bucketStartMs + $seconds * 1000, $activityIntervals, $cursor);
                $activityCursors[$uuid] = $cursor;
                $llmEnergy = $sampleWh * min(1.0, $activeSeconds / $seconds);
                $outsideEnergy = $sampleWh - $llmEnergy;
                $activityCoverage = $coverage;
            }
            $this->addBucket($buckets, (string) $row->entity_id, $bucketAt, $sampleWh, $coverage, max(0, $seconds - $coverage), $count,
                $llmEnergy, $outsideEnergy, $activityCoverage);
        }

        return [
            'buckets' => array_values($buckets),
            'activity_available' => $attributeActivity,
            'measured_output_tokens' => $attributeActivity ? $this->measuredOutputTokens($serverId, $from, $to) : null,
        ];
    }

    private function addBucket(array &$buckets, string $uuid, CarbonImmutable $at, float $energy, float $coverage, float $gap, int $count,
        ?float $llmEnergy = null, ?float $unattributedEnergy = null, float $activityCoverage = 0.0): void
    {
        $bucketAt = $at->startOfMinute()->toIso8601String();
        $key = $uuid.'|'.$bucketAt;
        $buckets[$key] ??= [
            'gpu_uuid' => $uuid, 'bucket_at' => $bucketAt, 'energy_wh' => 0.0, 'coverage_seconds' => 0.0,
            'gap_seconds' => 0.0, 'sample_count' => 0, 'llm_request_energy_wh' => null,
            'outside_attributed_llm_energy_wh' => null, 'llm_activity_coverage_seconds' => 0.0,
        ];
        $buckets[$key]['energy_wh'] += $energy;
        $buckets[$key]['coverage_seconds'] += $coverage;
        $buckets[$key]['gap_seconds'] += $gap;
        $buckets[$key]['sample_count'] += $count;
        if ($llmEnergy !== null && $unattributedEnergy !== null) {
            $buckets[$key]['llm_request_energy_wh'] ??= 0.0;
            $buckets[$key]['outside_attributed_llm_energy_wh'] ??= 0.0;
            $buckets[$key]['llm_request_energy_wh'] += $llmEnergy;
            $buckets[$key]['outside_attributed_llm_energy_wh'] += $unattributedEnergy;
            $buckets[$key]['llm_activity_coverage_seconds'] += $activityCoverage;
        }
    }

    /** @return array<int, array{start_ms: float, end_ms: float}> */
    private function llmActivityIntervals(string $serverId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = DB::table('llm_requests')->where('server_id', $serverId)->whereNotNull('queue_wait_ms')
            ->whereNotNull('finished_at')
            ->where('started_at', '<', $to->format('Y-m-d H:i:s.u'))
            ->where('finished_at', '>', $from->format('Y-m-d H:i:s.u'))
            ->orderBy('started_at')->get(['started_at', 'finished_at', 'queue_wait_ms']);
        $intervals = [];
        foreach ($rows as $row) {
            // started_at is emitted immediately before forwarding upstream, after
            // the gate has acquired its lease and completed any preparation.
            // queue_wait_ms is an independent earlier interval; adding it here
            // would shift the measured request window forward a second time.
            $start = CarbonImmutable::parse($row->started_at, 'UTC');
            $end = CarbonImmutable::parse($row->finished_at, 'UTC');
            if ($start->lessThan($from)) {
                $start = $from;
            }
            if ($end->greaterThan($to)) {
                $end = $to;
            }
            if ($end->greaterThan($start)) {
                $startMs = (float) $start->format('U.u') * 1000;
                $endMs = (float) $end->format('U.u') * 1000;
                $lastIndex = array_key_last($intervals);
                if ($lastIndex !== null && $startMs <= $intervals[$lastIndex]['end_ms']) {
                    if ($endMs > $intervals[$lastIndex]['end_ms']) {
                        $intervals[$lastIndex]['end_ms'] = $endMs;
                    }
                } else {
                    $intervals[] = ['start_ms' => $startMs, 'end_ms' => $endMs];
                }
            }
        }

        return $intervals;
    }

    private function measuredOutputTokens(string $serverId, CarbonImmutable $from, CarbonImmutable $to): ?int
    {
        $query = DB::table('llm_requests')->where('server_id', $serverId)
            ->whereBetween('started_at', [$from->format('Y-m-d H:i:s.u'), $to->format('Y-m-d H:i:s.u')])
            ->whereNotNull('finished_at')->where('finished_at', '<=', $to->format('Y-m-d H:i:s.u'))
            ->whereNotNull('queue_wait_ms')
            ->whereNotNull('completion_tokens');
        $count = (clone $query)->count();
        if ($count === 0) {
            return null;
        }

        return (int) $query->sum('completion_tokens');
    }

    /** @param array<int, array{start_ms: float, end_ms: float}> $intervals */
    private function overlapSeconds(float $startMs, float $endMs, array $intervals, int &$cursor): float
    {
        $overlapMs = 0.0;
        $count = count($intervals);
        while ($cursor < $count && $intervals[$cursor]['end_ms'] <= $startMs) {
            $cursor++;
        }
        for ($index = $cursor; $index < $count; $index++) {
            $intervalStartMs = $intervals[$index]['start_ms'];
            if ($intervalStartMs >= $endMs) {
                break;
            }
            $intervalEndMs = $intervals[$index]['end_ms'];
            $intervalStart = max($startMs, $intervalStartMs);
            $intervalEnd = min($endMs, $intervalEndMs);
            if ($intervalEnd > $intervalStart) {
                $overlapMs += $intervalEnd - $intervalStart;
            }
            if ($intervalEndMs >= $endMs) {
                $cursor = $index;
                break;
            }
            $cursor = $index + 1;
        }

        return min(($endMs - $startMs) / 1000, $overlapMs / 1000);
    }

    /** @param array<string, array<string, mixed>> $buckets */
    private function addBucketAtMilliseconds(array &$buckets, string $uuid, float $atMs, float $energy, float $coverage, float $gap, int $count,
        ?float $llmEnergy = null, ?float $unattributedEnergy = null, float $activityCoverage = 0.0): void
    {
        $bucketTimestamp = intdiv((int) floor($atMs / 1000), 60) * 60;
        $bucketAt = gmdate('Y-m-d\\TH:i:s\\+00:00', $bucketTimestamp);
        $key = $uuid.'|'.$bucketAt;
        $buckets[$key] ??= [
            'gpu_uuid' => $uuid, 'bucket_at' => $bucketAt, 'energy_wh' => 0.0, 'coverage_seconds' => 0.0,
            'gap_seconds' => 0.0, 'sample_count' => 0, 'llm_request_energy_wh' => null,
            'outside_attributed_llm_energy_wh' => null, 'llm_activity_coverage_seconds' => 0.0,
        ];
        $buckets[$key]['energy_wh'] += $energy;
        $buckets[$key]['coverage_seconds'] += $coverage;
        $buckets[$key]['gap_seconds'] += $gap;
        $buckets[$key]['sample_count'] += $count;
        if ($llmEnergy !== null && $unattributedEnergy !== null) {
            $buckets[$key]['llm_request_energy_wh'] ??= 0.0;
            $buckets[$key]['outside_attributed_llm_energy_wh'] ??= 0.0;
            $buckets[$key]['llm_request_energy_wh'] += $llmEnergy;
            $buckets[$key]['outside_attributed_llm_energy_wh'] += $unattributedEnergy;
            $buckets[$key]['llm_activity_coverage_seconds'] += $activityCoverage;
        }
    }

    private function rollupResolution(int $duration): int
    {
        return match (true) {
            $duration <= 24 * 3600 => 60,
            $duration <= 7 * 86400 => 900,
            $duration <= 30 * 86400 => 3600,
            default => 86400,
        };
    }

    private function emptyResponse(CarbonImmutable $from, CarbonImmutable $to, string $availability): JsonResponse
    {
        return response()->json(['success' => true, 'data' => ['summary' => null, 'gpus' => [], 'series' => []], 'availability' => $availability,
            'meta' => ['from_utc' => $from->toIso8601String(), 'to_utc' => $to->toIso8601String(), 'power_scope' => 'gpu_only']]);
    }
}
