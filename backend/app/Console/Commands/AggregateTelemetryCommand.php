<?php

namespace App\Console\Commands;

use App\Services\TelemetryMetricAccumulator as Metrics;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class AggregateTelemetryCommand extends Command
{
    protected $signature = 'telemetry:aggregate {--once : Aggregate one bounded window per source and tier}';

    protected $description = 'Create mergeable minute, 15-minute, hourly and daily telemetry rollups.';

    private const SOURCE_MAP = [
        'system' => ['table' => 'system_samples', 'time' => 'sampled_at', 'entity' => null, 'gauges' => [
            'cpu_usage_percent', 'cpu_temperature_c', 'uptime_seconds', 'memory_total_bytes', 'memory_used_bytes',
            'memory_available_bytes', 'memory_free_bytes', 'swap_total_bytes', 'swap_used_bytes', 'load_1', 'load_5',
            'load_15', 'root_disk_total_bytes', 'root_disk_used_bytes', 'root_disk_free_bytes', 'ai_disk_total_bytes',
            'ai_disk_used_bytes', 'ai_disk_free_bytes', 'process_count', 'cpu_user_percent', 'cpu_system_percent',
            'cpu_idle_percent', 'cpu_iowait_percent', 'cpu_steal_percent', 'thread_count',
        ], 'counters' => ['swap_in_bytes_total', 'swap_out_bytes_total', 'oom_kill_total']],
        'cpu_core' => ['table' => 'cpu_core_samples', 'time' => 'sampled_at', 'entity' => 'core_index',
            'gauges' => ['usage_percent', 'frequency_mhz', 'temperature_c'], 'counters' => []],
        'gpu' => ['table' => 'gpu_samples', 'time' => 'sampled_at', 'entity' => 'gpu_uuid', 'gauges' => [
            'temperature_c', 'memory_temperature_c', 'hotspot_temperature_c', 'gpu_utilization_percent',
            'memory_utilization_percent', 'memory_total_bytes', 'memory_used_bytes', 'memory_free_bytes',
            'power_usage_watts', 'power_limit_watts', 'fan_speed_percent', 'graphics_clock_mhz', 'memory_clock_mhz',
            'pcie_generation_current', 'pcie_generation_max', 'pcie_width_current', 'pcie_width_max',
        ], 'counters' => ['pcie_rx_bytes_total', 'pcie_tx_bytes_total'], 'categories' => ['pstate']],
        'network' => ['table' => 'network_samples', 'time' => 'sampled_at', 'entity' => 'interface_name', 'gauges' => [],
            'counters' => ['rx_bytes_total', 'tx_bytes_total', 'rx_packets_total', 'tx_packets_total', 'rx_errors_total',
                'tx_errors_total', 'rx_dropped_total', 'tx_dropped_total']],
        'disk' => ['table' => 'disk_samples', 'time' => 'sampled_at', 'entity' => 'device_name', 'gauges' => [],
            'counters' => ['read_bytes_total', 'written_bytes_total', 'read_operations_total', 'read_time_ms_total',
                'write_operations_total', 'write_time_ms_total', 'io_time_ms_total']],
        'filesystem' => ['table' => 'filesystem_samples', 'time' => 'sampled_at', 'entity' => 'mount_point', 'gauges' => [
            'total_bytes', 'used_bytes', 'available_bytes', 'reserved_bytes', 'usage_percent',
            'inodes_total', 'inodes_used', 'inodes_available',
        ], 'counters' => []],
        'process_count' => ['table' => 'gpu_process_snapshots', 'time' => 'sampled_at', 'entity' => null,
            'gauges' => ['process_count'], 'counters' => []],
        'service' => ['table' => 'service_samples', 'time' => 'sampled_at', 'entity' => 'unit', 'gauges' => ['memory_current_bytes'],
            'counters' => ['cpu_usage_nsec', 'restart_count'], 'categories' => ['load_state', 'active_state', 'sub_state', 'unit_file_state']],
        'container' => ['table' => 'container_samples', 'time' => 'sampled_at', 'entity' => 'container_id', 'gauges' => [
            'memory_current_bytes', 'memory_limit_bytes', 'pids_current', 'pids_limit',
        ], 'counters' => [
            'cpu_usage_usec', 'cpu_user_usec', 'cpu_system_usec', 'cpu_nr_periods', 'cpu_nr_throttled', 'cpu_throttled_usec',
            'io_read_bytes_total', 'io_written_bytes_total', 'io_read_operations_total', 'io_write_operations_total',
            'network_rx_bytes_total', 'network_tx_bytes_total', 'network_rx_packets_total', 'network_tx_packets_total',
            'network_rx_errors_total', 'network_tx_errors_total', 'network_rx_dropped_total', 'network_tx_dropped_total',
            'docker_restart_count',
        ], 'categories' => ['scope_populated']],
        'model' => ['table' => 'model_runtime_samples', 'time' => 'sampled_at', 'entity' => 'model_id', 'gauges' => [
            'active_slots', 'context_per_slot', 'requests_processing', 'requests_deferred', 'active_prompt_tokens',
            'active_prompt_tokens_processed', 'active_prompt_tokens_cached', 'active_decode_tokens', 'active_output_budget_tokens',
        ], 'counters' => [
            'prompt_tokens_total', 'prompt_tokens_cached_total', 'decode_tokens_total',
            'prompt_seconds_total', 'decode_seconds_total',
        ], 'categories' => ['status']],
    ];

    private const TIERS = [60 => 1, 900 => 60, 3600 => 900, 86400 => 3600];

    public function handle(): int
    {
        $directory = storage_path('app/telemetry');
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            $this->error('Telemetry lock directory is unavailable.');

            return self::FAILURE;
        }
        $lockPath = $directory.'/aggregate.lock';
        $lock = fopen($lockPath, 'c');
        if (! is_resource($lock) || ! flock($lock, LOCK_EX | LOCK_NB)) {
            $this->line('Another telemetry aggregation run is active.');

            return self::SUCCESS;
        }

        $startedAt = microtime(true);
        $maxHours = max(1, min(6, (int) config('telemetry.rollup_max_hours_per_run', 1)));
        $now = CarbonImmutable::now('UTC');
        $safeThrough = $now->subMinutes(2)->startOfMinute();
        $written = 0;
        try {
            $freeBytes = $this->recentFreeBytes($now);
            $floor = (int) config('telemetry.disk_floor_bytes', 32_212_254_720);
            if ($freeBytes === null) {
                Log::warning('Telemetry aggregation paused because the latest disk-space sample is missing or stale.');
                $this->error('Aggregation paused: a fresh disk-space sample is required to enforce the free-space floor.');

                return self::FAILURE;
            }
            if ($freeBytes !== null && $freeBytes < $floor) {
                Log::critical('Telemetry aggregation paused below configured free-space floor.', [
                    'free_bytes' => $freeBytes,
                    'floor_bytes' => $floor,
                ]);
                $this->error('Aggregation paused: the latest real disk sample is below the configured safety floor.');

                return self::FAILURE;
            }
            if ($freeBytes !== null && $freeBytes < (int) config('telemetry.disk_warning_bytes', 37_580_953_600)) {
                Log::warning('Telemetry storage is approaching the free-space reserve.', ['free_bytes' => $freeBytes]);
            }

            foreach (self::SOURCE_MAP as $source => $definition) {
                $written += $this->aggregateRawSource($source, $definition, $safeThrough, $maxHours);
            }
            foreach (self::TIERS as $targetSeconds => $childSeconds) {
                $written += $this->aggregateRollupTier($targetSeconds, $childSeconds, $safeThrough, $maxHours);
            }

            $this->line('Telemetry rollup rows upserted='.$written.' elapsed_ms='.(int) ((microtime(true) - $startedAt) * 1000));

            return self::SUCCESS;
        } catch (Throwable $exception) {
            Log::error('Telemetry rollup failed.', ['exception' => $exception::class]);
            $this->error('Telemetry rollup failed (details recorded without payloads).');

            return self::FAILURE;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function aggregateRawSource(string $source, array $definition, CarbonImmutable $safeThrough, int $maxHours): int
    {
        $table = $definition['table'];
        $time = $definition['time'];
        $serverIds = DB::table($table)->select('server_id')->distinct()->pluck('server_id');
        $written = 0;
        foreach ($serverIds as $serverId) {
            $oldest = DB::table($table)->where('server_id', $serverId)->min($time);
            if ($oldest === null) {
                continue;
            }
            $lastBucket = DB::table('telemetry_rollups')->where('server_id', $serverId)->where('source', $source)
                ->where('bucket_seconds', 60)->max('bucket_at');
            $start = $lastBucket === null
                ? CarbonImmutable::parse($oldest, 'UTC')->startOfMinute()
                : CarbonImmutable::parse($lastBucket, 'UTC')->addMinute();
            if ($start->greaterThanOrEqualTo($safeThrough)) {
                continue;
            }

            $end = min($safeThrough->getTimestamp(), $start->addHours($maxHours)->getTimestamp());
            $endAt = CarbonImmutable::createFromTimestampUTC($end);
            $columns = array_values(array_unique(array_merge([$time], $definition['entity'] ? [$definition['entity']] : [],
                $definition['gauges'], $definition['counters'], $definition['categories'] ?? [], ['server_id'])));
            $rows = DB::table($table)->select($columns)->where('server_id', $serverId)
                ->where($time, '>=', $start->format('Y-m-d H:i:s'))->where($time, '<', $endAt->format('Y-m-d H:i:s'))
                ->orderBy($time)->get();
            $groups = [];
            foreach ($rows as $row) {
                $entity = $definition['entity'] === null ? 'host' : (string) ($row->{$definition['entity']} ?? 'unknown');
                $bucketAt = CarbonImmutable::parse($row->{$time}, 'UTC')->startOfMinute()->format('Y-m-d H:i:s');
                $key = $row->server_id.'|'.$entity.'|'.$bucketAt;
                if (! isset($groups[$key])) {
                    $groups[$key] = ['server_id' => $row->server_id, 'entity_id' => $entity, 'bucket_at' => $bucketAt, 'sample_count' => 0, 'metrics' => []];
                }
                $groups[$key]['sample_count']++;
                foreach ($definition['gauges'] as $metric) {
                    Metrics::gauge($groups[$key]['metrics'], $metric, $row->{$metric} ?? null);
                }
                foreach ($definition['counters'] as $metric) {
                    Metrics::counter($groups[$key]['metrics'], $metric, $row->{$metric} ?? null);
                }
                foreach ($definition['categories'] ?? [] as $field) {
                    $value = strtolower(trim((string) ($row->{$field} ?? '')));
                    if ($value !== '') {
                        Metrics::gauge($groups[$key]['metrics'], $field.':'.substr($value, 0, 40), 1);
                    }
                }
            }
            $written += $this->upsertGroups($source, 60, $groups);
        }

        return $written;
    }

    private function aggregateRollupTier(int $targetSeconds, int $childSeconds, CarbonImmutable $safeThrough, int $maxHours): int
    {
        $sourceNames = DB::table('telemetry_rollups')->where('bucket_seconds', $childSeconds)->select('server_id', 'source')->distinct()->get();
        $written = 0;
        foreach ($sourceNames as $sourceRow) {
            $source = (string) $sourceRow->source;
            $serverId = (string) $sourceRow->server_id;
            $oldest = DB::table('telemetry_rollups')->where('server_id', $serverId)->where('source', $source)->where('bucket_seconds', $childSeconds)->min('bucket_at');
            if ($oldest === null) {
                continue;
            }
            $last = DB::table('telemetry_rollups')->where('server_id', $serverId)->where('source', $source)->where('bucket_seconds', $targetSeconds)->max('bucket_at');
            $start = $last === null
                ? CarbonImmutable::createFromTimestampUTC((int) floor(CarbonImmutable::parse($oldest, 'UTC')->getTimestamp() / $targetSeconds) * $targetSeconds)
                : CarbonImmutable::parse($last, 'UTC')->addSeconds($targetSeconds);
            if ($start->greaterThanOrEqualTo($safeThrough)) {
                continue;
            }
            $windowSeconds = max($targetSeconds, min($maxHours * 3600, $targetSeconds * 360));
            $completeEndTimestamp = (int) floor($safeThrough->getTimestamp() / $targetSeconds) * $targetSeconds;
            $end = CarbonImmutable::createFromTimestampUTC(min($completeEndTimestamp, $start->getTimestamp() + $windowSeconds));
            if ($end->lessThanOrEqualTo($start)) {
                continue;
            }
            $children = DB::table('telemetry_rollups')->where('server_id', $serverId)->where('source', $source)->where('bucket_seconds', $childSeconds)
                ->where('bucket_at', '>=', $start->format('Y-m-d H:i:s'))->where('bucket_at', '<', $end->format('Y-m-d H:i:s'))
                ->orderBy('bucket_at')->get(['server_id', 'entity_id', 'bucket_at', 'sample_count', 'metrics']);
            $groups = [];
            foreach ($children as $child) {
                $bucketAt = CarbonImmutable::parse($child->bucket_at, 'UTC');
                $targetAt = CarbonImmutable::createFromTimestampUTC((int) floor($bucketAt->getTimestamp() / $targetSeconds) * $targetSeconds)->format('Y-m-d H:i:s');
                $key = $child->server_id.'|'.$child->entity_id.'|'.$targetAt;
                if (! isset($groups[$key])) {
                    $groups[$key] = ['server_id' => $child->server_id, 'entity_id' => $child->entity_id,
                        'bucket_at' => $targetAt, 'sample_count' => 0, 'metrics' => []];
                }
                $groups[$key]['sample_count'] += (int) $child->sample_count;
                Metrics::merge($groups[$key]['metrics'], json_decode((string) $child->metrics, true) ?: []);
            }
            $written += $this->upsertGroups((string) $source, $targetSeconds, $groups);
        }

        return $written;
    }

    private function upsertGroups(string $source, int $seconds, array $groups): int
    {
        $rows = [];
        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
        foreach ($groups as $group) {
            $rows[] = [
                'server_id' => $group['server_id'], 'source' => $source, 'entity_id' => substr((string) $group['entity_id'], 0, 128),
                'bucket_seconds' => $seconds, 'bucket_at' => $group['bucket_at'], 'sample_count' => $group['sample_count'],
                'metrics' => json_encode($group['metrics'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                'created_at' => $now, 'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('telemetry_rollups')->upsert($chunk,
                ['server_id', 'source', 'entity_id', 'bucket_seconds', 'bucket_at'], ['sample_count', 'metrics', 'updated_at']);
        }

        return count($rows);
    }

    private function recentFreeBytes(CarbonImmutable $now): ?int
    {
        $latest = DB::table('system_samples')->whereNotNull('ai_disk_free_bytes')->orderByDesc('sampled_at')->first(['ai_disk_free_bytes', 'sampled_at']);
        if ($latest === null) {
            return null;
        }

        $sampledAt = CarbonImmutable::parse($latest->sampled_at, 'UTC');
        $ageSeconds = $sampledAt->diffInSeconds($now, false);
        if ($ageSeconds < -5 || $ageSeconds > 60) {
            return null;
        }

        return (int) $latest->ai_disk_free_bytes;
    }
}
