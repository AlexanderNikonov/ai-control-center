<?php

namespace App\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TelemetryExportController extends Controller
{
    /**
     * Export persisted telemetry in bounded-memory chunks. The exported rows retain
     * their raw/rollup resolution so consumers never mistake aggregates for samples.
     */
    public function __invoke(Request $request): StreamedResponse
    {
        $sources = $this->sources();
        $validated = $request->validate([
            'source' => ['required', 'in:'.implode(',', array_keys($sources))],
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
            'entity' => ['nullable', 'string', 'max:191'],
            'format' => ['required', 'in:csv,json'],
        ]);
        $source = $validated['source'];
        $definition = $sources[$source];
        abort_if($definition['entity'] === null && isset($validated['entity']), 422, 'Этот источник не поддерживает выбор сущности.');

        $from = CarbonImmutable::parse($validated['from'])->utc();
        $to = CarbonImmutable::parse($validated['to'])->utc();
        $fromSql = $from->format('Y-m-d H:i:s.u');
        $toSql = $to->format('Y-m-d H:i:s.u');
        $serverId = DB::table('telemetry_servers')->orderByDesc('last_seen_at')->value('id');
        $format = $validated['format'];
        $entity = $validated['entity'] ?? null;
        $filename = sprintf('telemetry-%s-%s-%s.%s', $source, $from->format('Ymd-His'), $to->format('Ymd-His'), $format);

        return response()->streamDownload(function () use ($definition, $source, $serverId, $fromSql, $toSql, $from, $to, $format, $entity): void {
            $output = fopen('php://output', 'wb');
            if ($output === false) {
                return;
            }

            if ($format === 'csv') {
                fwrite($output, "\xEF\xBB\xBF");
                fputcsv($output, ['source', 'sampled_at_utc', 'resolution_seconds', 'aggregation', 'entity_id', 'sample_count', 'values_json'], ';', '"', '\\');
            } else {
                fwrite($output, '{"meta":');
                fwrite($output, json_encode([
                    'source' => $source,
                    'from_utc' => $from->toIso8601String(),
                    'to_utc' => $to->toIso8601String(),
                    'server_id' => $serverId,
                    'retention_note' => in_array($source, ['model_events', 'incidents'], true)
                        ? 'Экспорт содержит только сохранённые события; пропущенные события не реконструируются.'
                        : 'Экспорт содержит сохранённые raw samples и доступные rollups выбранного диапазона. Уровень агрегации указан у каждой строки; отсутствующие периоды не восстанавливаются.',
                    'ordering' => in_array($source, ['model_events', 'incidents'], true)
                        ? 'event_rows; use sampled_at_utc for time ordering'
                        : 'raw_rows_then_rollups; use sampled_at_utc for time ordering',
                    'overlap_note' => in_array($source, ['model_events', 'incidents'], true)
                        ? null
                        : 'Raw samples и rollup buckets могут описывать пересекающиеся временные интервалы; не суммируйте оба уровня одновременно.',
                    'partial_rollup_buckets_excluded' => ! in_array($source, ['model_events', 'incidents'], true),
                    'rollups_available' => $definition['rollup'] !== null,
                    'range_semantics' => $source === 'incidents'
                        ? 'Включаются инциденты, пересекающие выбранный интервал; sampled_at_utc сохраняет исходное first_seen_at, которое может быть раньше начала диапазона.'
                        : null,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
                fwrite($output, ',"data":[');
                $this->flushOutput();
            }

            $first = true;
            if ($serverId !== null) {
                if ($source === 'gpu_process') {
                    $this->writeGpuProcessRows($output, $serverId, $fromSql, $toSql, $entity, $format, $first);
                } elseif ($source === 'model_events') {
                    $this->writeModelEventRows($output, $serverId, $fromSql, $toSql, $entity, $format, $first);
                } elseif ($source === 'incidents') {
                    $this->writeIncidentRows($output, $serverId, $fromSql, $toSql, $entity, $format, $first);
                } else {
                    $this->writeRawRows($output, $definition, $source, $serverId, $fromSql, $toSql, $entity, $format, $first);
                }
                $this->writeRollupRows($output, $definition, $source, $serverId, $from, $to, $entity, $format, $first);
            }

            if ($format === 'json') {
                fwrite($output, ']}');
            }
            fclose($output);
        }, $filename, [
            'Content-Type' => $format === 'csv' ? 'text/csv; charset=UTF-8' : 'application/json; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /** @param resource $output */
    private function writeRawRows($output, array $definition, string $source, string $serverId, string $from, string $to, ?string $entity, string $format, bool &$first): void
    {
        $selectedColumns = array_values(array_unique(array_filter([
            'id', 'sampled_at', $definition['entity'], ...$definition['columns'],
        ])));
        $query = DB::table($definition['table'])->select($selectedColumns)->where('server_id', $serverId)
            ->whereBetween('sampled_at', [$from, $to]);
        if ($definition['entity'] !== null && $entity !== null) {
            $query->where($definition['entity'], $entity);
        }

        $query->orderBy('id')->chunkById(500, function ($rows) use ($output, $definition, $source, $format, &$first): void {
            foreach ($rows as $row) {
                $rowValues = (array) $row;
                $entityId = $definition['entity'] === null ? null : ($rowValues[$definition['entity']] ?? null);
                $values = array_intersect_key($rowValues, array_flip($definition['columns']));
                $this->writeRow($output, [
                    'source' => $source,
                    'sampled_at_utc' => CarbonImmutable::parse($row->sampled_at, 'UTC')->toIso8601String(),
                    'resolution_seconds' => $definition['raw_resolution'],
                    'aggregation' => 'raw',
                    'entity_id' => $entityId,
                    'sample_count' => 1,
                    'values' => $values,
                ], $format, $first);
            }
            $this->flushOutput();
        }, 'id');
    }

    /** @param resource $output */
    private function writeGpuProcessRows($output, string $serverId, string $from, string $to, ?string $gpuUuid, string $format, bool &$first): void
    {
        $query = DB::table('gpu_process_samples as samples')
            ->join('gpu_process_lifecycles as lifecycles', 'lifecycles.id', '=', 'samples.process_lifecycle_id')
            ->where('lifecycles.server_id', $serverId)
            ->whereBetween('samples.sampled_at', [$from, $to]);
        if ($gpuUuid !== null) {
            $query->where('lifecycles.gpu_uuid', $gpuUuid);
        }

        $query->select([
            'samples.id', 'samples.sampled_at', 'samples.model_id as sample_model_id',
            'samples.used_vram_bytes', 'samples.gpu_utilization_percent',
            'lifecycles.gpu_uuid', 'lifecycles.pid', 'lifecycles.boot_id', 'lifecycles.process_start_ticks',
            'lifecycles.identity_confident', 'lifecycles.process_name', 'lifecycles.service_unit',
            'lifecycles.container_id', 'lifecycles.model_id as lifecycle_model_id', 'lifecycles.workload_type',
            'lifecycles.process_started_at', 'lifecycles.first_seen_at', 'lifecycles.ended_observed_at',
            'lifecycles.peak_vram_bytes',
        ])->orderBy('samples.id')->chunkById(500, function ($rows) use ($output, $format, &$first): void {
            foreach ($rows as $row) {
                $values = (array) $row;
                unset($values['id'], $values['sampled_at'], $values['gpu_uuid']);
                $this->writeRow($output, [
                    'source' => 'gpu_process',
                    'sampled_at_utc' => CarbonImmutable::parse($row->sampled_at, 'UTC')->toIso8601String(),
                    'resolution_seconds' => 10,
                    'aggregation' => 'raw',
                    'entity_id' => $row->gpu_uuid,
                    'sample_count' => 1,
                    'values' => $values,
                ], $format, $first);
            }
            $this->flushOutput();
        }, 'samples.id', 'id');
    }

    /** @param resource $output */
    private function writeModelEventRows($output, string $serverId, string $from, string $to, ?string $modelId, string $format, bool &$first): void
    {
        $query = DB::table('model_lifecycle_events')->where('server_id', $serverId)
            ->whereBetween('observed_at', [$from, $to]);
        if ($modelId !== null) {
            $query->where('model_id', $modelId);
        }

        $query->select(['id', 'model_id', 'event_type', 'from_status', 'to_status', 'observed_at', 'source'])
            ->orderBy('id')->chunkById(500, function ($rows) use ($output, $format, &$first): void {
                foreach ($rows as $row) {
                    $this->writeRow($output, [
                        'source' => 'model_events',
                        'sampled_at_utc' => CarbonImmutable::parse($row->observed_at, 'UTC')->toIso8601String(),
                        'resolution_seconds' => null,
                        'aggregation' => 'event',
                        'entity_id' => $row->model_id,
                        'sample_count' => 1,
                        'values' => [
                            'event_type' => $row->event_type,
                            'from_status' => $row->from_status,
                            'to_status' => $row->to_status,
                            'source' => $row->source,
                        ],
                    ], $format, $first);
                }
                $this->flushOutput();
            }, 'id');
    }

    /** @param resource $output */
    private function writeIncidentRows($output, string $serverId, string $from, string $to, ?string $entityKey, string $format, bool &$first): void
    {
        $query = DB::table('alert_incidents as incidents')
            ->join('alert_rules as rules', 'rules.id', '=', 'incidents.alert_rule_id')
            ->where('incidents.server_id', $serverId)
            ->where('incidents.first_seen_at', '<=', $to)
            ->where(function ($query) use ($from): void {
                $query->whereNull('incidents.recovered_at')->orWhere('incidents.recovered_at', '>=', $from);
            });
        if ($entityKey !== null) {
            $query->where('incidents.entity_key', $entityKey);
        }

        $query->select([
            'incidents.id', 'incidents.entity_key', 'incidents.severity', 'incidents.status',
            'incidents.observed_value', 'incidents.threshold_value', 'incidents.source_state',
            'incidents.first_seen_at', 'incidents.last_seen_at', 'incidents.recovered_at', 'incidents.acknowledged_at',
            'rules.rule_key', 'rules.name as rule_name',
        ])->orderBy('incidents.id')->chunkById(500, function ($rows) use ($output, $format, &$first): void {
            foreach ($rows as $row) {
                $this->writeRow($output, [
                    'source' => 'incidents',
                    'sampled_at_utc' => CarbonImmutable::parse($row->first_seen_at, 'UTC')->toIso8601String(),
                    'resolution_seconds' => null,
                    'aggregation' => 'event',
                    'entity_id' => $row->entity_key,
                    'sample_count' => 1,
                    'values' => [
                        'rule_key' => $row->rule_key,
                        'rule_name' => $row->rule_name,
                        'severity' => $row->severity,
                        'status' => $row->status,
                        'observed_value' => $row->observed_value === null ? null : (float) $row->observed_value,
                        'threshold_value' => $row->threshold_value === null ? null : (float) $row->threshold_value,
                        'source_state' => $row->source_state,
                        'first_seen_at_utc' => CarbonImmutable::parse($row->first_seen_at, 'UTC')->toIso8601String(),
                        'last_seen_at_utc' => CarbonImmutable::parse($row->last_seen_at, 'UTC')->toIso8601String(),
                        'acknowledged_at_utc' => $row->acknowledged_at === null
                            ? null : CarbonImmutable::parse($row->acknowledged_at, 'UTC')->toIso8601String(),
                        'recovered_at_utc' => $row->recovered_at === null
                            ? null : CarbonImmutable::parse($row->recovered_at, 'UTC')->toIso8601String(),
                    ],
                ], $format, $first);
            }
            $this->flushOutput();
        }, 'incidents.id', 'id');
    }

    /** @param resource $output */
    private function writeRollupRows($output, array $definition, string $source, string $serverId, CarbonImmutable $from, CarbonImmutable $to, ?string $entity, string $format, bool &$first): void
    {
        if ($definition['rollup'] === null) {
            return;
        }
        foreach ([60, 900, 3600, 86400] as $seconds) {
            $firstBucket = CarbonImmutable::createFromTimestampUTC((int) (floor($from->getTimestamp() / $seconds) * $seconds));
            if ($firstBucket->lessThan($from)) {
                $firstBucket = $firstBucket->addSeconds($seconds);
            }
            $lastBucket = CarbonImmutable::createFromTimestampUTC((int) (floor($to->getTimestamp() / $seconds) * $seconds));
            if ($lastBucket->addSeconds($seconds)->greaterThan($to)) {
                $lastBucket = $lastBucket->subSeconds($seconds);
            }
            if ($firstBucket->greaterThan($lastBucket)) {
                continue;
            }

            $query = DB::table('telemetry_rollups')->where('server_id', $serverId)->where('source', $definition['rollup'])
                ->where('bucket_seconds', $seconds)
                ->whereBetween('bucket_at', [$firstBucket->format('Y-m-d H:i:s'), $lastBucket->format('Y-m-d H:i:s')]);
            if ($entity !== null) {
                $query->where('entity_id', $entity);
            }

            $query->orderBy('id')->chunkById(500, function ($rows) use ($output, $source, $format, $definition, &$first): void {
                foreach ($rows as $row) {
                    $metrics = json_decode((string) $row->metrics, true);
                    $this->writeRow($output, [
                        'source' => $source,
                        'sampled_at_utc' => CarbonImmutable::parse($row->bucket_at, 'UTC')->toIso8601String(),
                        'resolution_seconds' => (int) $row->bucket_seconds,
                        'aggregation' => 'rollup',
                        'entity_id' => $row->entity_id,
                        'sample_count' => (int) $row->sample_count,
                        'values' => is_array($metrics) ? $this->filterRollupMetrics($metrics, $definition) : [],
                    ], $format, $first);
                }
                $this->flushOutput();
            }, 'id');
        }
    }

    /** @param resource $output */
    private function writeRow($output, array $row, string $format, bool &$first): void
    {
        $values = json_encode($row['values'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($format === 'csv') {
            fputcsv($output, [
                $row['source'], $row['sampled_at_utc'], $row['resolution_seconds'], $row['aggregation'],
                $this->safeCsvCell($row['entity_id']), $row['sample_count'], $values,
            ], ';', '"', '\\');

            return;
        }

        if (! $first) {
            fwrite($output, ',');
        }
        fwrite($output, json_encode([
            'source' => $row['source'],
            'sampled_at_utc' => $row['sampled_at_utc'],
            'resolution_seconds' => $row['resolution_seconds'],
            'aggregation' => $row['aggregation'],
            'entity_id' => $row['entity_id'],
            'sample_count' => $row['sample_count'],
            'values' => $row['values'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        $first = false;
    }

    private function safeCsvCell(?string $value): ?string
    {
        return $value !== null && preg_match('/\A[\x00-\x20]*[=+@-]/u', $value) === 1 ? "'".$value : $value;
    }

    private function filterRollupMetrics(array $metrics, array $definition): array
    {
        $allowed = array_fill_keys($definition['columns'], true);
        foreach ($definition['categories'] as $category => $values) {
            if ($values === null) {
                foreach (array_keys($metrics) as $name) {
                    $prefix = $category.':';
                    if (str_starts_with((string) $name, $prefix)
                        && preg_match('/\A[a-z0-9][a-z0-9-]{0,39}\z/i', substr((string) $name, strlen($prefix))) === 1) {
                        $allowed[$name] = true;
                    }
                }

                continue;
            }
            foreach ($values as $value) {
                $allowed[$category.':'.$value] = true;
            }
        }

        $safe = [];
        $statFields = array_fill_keys(['count', 'min', 'max', 'sum', 'first', 'last', 'delta', 'resets'], true);
        foreach (array_intersect_key($metrics, $allowed) as $name => $stat) {
            if (! is_array($stat)) {
                continue;
            }
            $safe[$name] = array_intersect_key($stat, $statFields);
        }

        return $safe;
    }

    private function flushOutput(): void
    {
        if (ob_get_level() > 0) {
            ob_flush();
        }
        flush();
    }

    /** @return array<string, array{table:?string,entity:?string,rollup:?string,raw_resolution:int}> */
    private function sources(): array
    {
        $system = [
            'cpu_usage_percent', 'cpu_temperature_c', 'cpu_user_percent', 'cpu_system_percent', 'cpu_idle_percent',
            'cpu_iowait_percent', 'cpu_steal_percent', 'memory_total_bytes', 'memory_used_bytes', 'memory_available_bytes',
            'memory_free_bytes', 'swap_total_bytes', 'swap_used_bytes', 'swap_in_bytes_total', 'swap_out_bytes_total',
            'oom_kill_total', 'thread_count', 'load_1', 'load_5', 'load_15', 'root_disk_total_bytes',
            'root_disk_used_bytes', 'root_disk_free_bytes', 'ai_disk_total_bytes', 'ai_disk_used_bytes',
            'ai_disk_free_bytes', 'uptime_seconds', 'process_count',
        ];
        $modelStatuses = ['unloaded', 'queued', 'loading', 'loaded', 'unloading', 'load_error', 'unknown'];

        return [
            'system' => ['table' => 'system_samples', 'entity' => null, 'rollup' => 'system', 'raw_resolution' => 5, 'columns' => $system, 'categories' => []],
            'gpu' => ['table' => 'gpu_samples', 'entity' => 'gpu_uuid', 'rollup' => 'gpu', 'raw_resolution' => 5, 'columns' => [
                'temperature_c', 'memory_temperature_c', 'hotspot_temperature_c', 'gpu_utilization_percent',
                'memory_utilization_percent', 'memory_total_bytes', 'memory_used_bytes', 'memory_free_bytes',
                'power_usage_watts', 'power_limit_watts', 'fan_speed_percent', 'graphics_clock_mhz', 'memory_clock_mhz',
                'pstate', 'pcie_generation_current', 'pcie_generation_max', 'pcie_width_current', 'pcie_width_max',
                'pcie_rx_bytes_total', 'pcie_tx_bytes_total', 'throttle_reasons',
            ], 'categories' => ['pstate' => [...array_map(static fn (int $state): string => 'p'.$state, range(0, 15)), 'unknown']]],
            'cpu_core' => ['table' => 'cpu_core_samples', 'entity' => 'core_index', 'rollup' => 'cpu_core', 'raw_resolution' => 5, 'columns' => ['usage_percent', 'frequency_mhz', 'temperature_c'], 'categories' => []],
            'network' => ['table' => 'network_samples', 'entity' => 'interface_name', 'rollup' => 'network', 'raw_resolution' => 5, 'columns' => ['rx_bytes_total', 'tx_bytes_total', 'rx_packets_total', 'tx_packets_total', 'rx_errors_total', 'tx_errors_total', 'rx_dropped_total', 'tx_dropped_total'], 'categories' => []],
            'disk' => ['table' => 'disk_samples', 'entity' => 'device_name', 'rollup' => 'disk', 'raw_resolution' => 5, 'columns' => ['read_bytes_total', 'written_bytes_total', 'read_operations_total', 'read_time_ms_total', 'write_operations_total', 'write_time_ms_total', 'io_time_ms_total'], 'categories' => []],
            'filesystem' => ['table' => 'filesystem_samples', 'entity' => 'mount_point', 'rollup' => 'filesystem', 'raw_resolution' => 30, 'columns' => ['device_name', 'filesystem_type', 'total_bytes', 'used_bytes', 'available_bytes', 'reserved_bytes', 'usage_percent', 'inodes_total', 'inodes_used', 'inodes_available'], 'categories' => []],
            'directory_size' => ['table' => 'directory_size_samples', 'entity' => 'scope', 'rollup' => null, 'raw_resolution' => 43200, 'columns' => ['size_bytes', 'availability', 'reason_code'], 'categories' => ['availability' => ['available', 'unavailable'], 'reason_code' => ['source_unavailable', 'scan_timeout', 'measurement_unavailable']]],
            'service' => ['table' => 'service_samples', 'entity' => 'unit', 'rollup' => 'service', 'raw_resolution' => 30, 'columns' => ['load_state', 'active_state', 'sub_state', 'unit_file_state', 'restart_count', 'main_pid', 'memory_current_bytes', 'cpu_usage_nsec', 'active_since'], 'categories' => [
                'load_state' => null, 'active_state' => null, 'sub_state' => null, 'unit_file_state' => null,
            ]],
            'container' => ['table' => 'container_samples', 'entity' => 'container_id', 'rollup' => 'container', 'raw_resolution' => 15, 'columns' => ['memory_current_bytes', 'memory_limit_bytes', 'cpu_usage_usec', 'cpu_user_usec', 'cpu_system_usec', 'cpu_nr_periods', 'cpu_nr_throttled', 'cpu_throttled_usec', 'pids_current', 'pids_limit', 'io_read_bytes_total', 'io_written_bytes_total', 'io_read_operations_total', 'io_write_operations_total'], 'categories' => ['scope_populated' => ['0', '1']]],
            'model' => ['table' => 'model_runtime_samples', 'entity' => 'model_id', 'rollup' => 'model', 'raw_resolution' => 5, 'columns' => ['status', 'active_slots', 'context_per_slot', 'prompt_tokens_total', 'prompt_tokens_cached_total', 'decode_tokens_total', 'requests_processing', 'requests_deferred', 'prompt_seconds_total', 'decode_seconds_total', 'active_prompt_tokens', 'active_prompt_tokens_processed', 'active_prompt_tokens_cached', 'active_decode_tokens', 'active_output_budget_tokens'], 'categories' => ['status' => $modelStatuses]],
            'model_events' => ['table' => null, 'entity' => 'model_id', 'rollup' => null, 'raw_resolution' => 15, 'columns' => [], 'categories' => []],
            'incidents' => ['table' => null, 'entity' => 'entity_key', 'rollup' => null, 'raw_resolution' => 0, 'columns' => [], 'categories' => []],
            'gpu_process' => ['table' => null, 'entity' => 'gpu_uuid', 'rollup' => null, 'raw_resolution' => 10, 'columns' => [], 'categories' => []],
        ];
    }
}
