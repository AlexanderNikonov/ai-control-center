<?php

namespace App\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TelemetryController extends Controller
{
    public function status(): JsonResponse
    {
        $server = DB::table('telemetry_servers')->orderByDesc('last_seen_at')->first();
        $health = $server
            ? DB::table('telemetry_collector_health')->where('server_id', $server->id)->first()
            : null;

        return response()->json([
            'success' => true,
            'data' => [
                'collector' => $health ? [
                    'status' => $health->status,
                    'last_attempt_at' => $health->last_attempt_at,
                    'last_success_at' => $health->last_success_at,
                    'last_error_code' => $health->last_error_code,
                    'consecutive_errors' => (int) $health->consecutive_errors,
                    'queued_snapshots' => (int) $health->queued_snapshots,
                    'queued_bytes' => (int) $health->queued_bytes,
                    'dropped_samples' => (int) $health->dropped_samples,
                    'persisted_snapshots' => (int) $health->persisted_snapshots,
                    'heartbeat_age_seconds' => $health->updated_at
                        ? max(0, CarbonImmutable::parse($health->updated_at, 'UTC')->diffInSeconds(now('UTC'), false))
                        : null,
                ] : null,
                'server' => $server,
                'latest_samples' => $server ? [
                    'system' => DB::table('system_samples')->where('server_id', $server->id)->max('sampled_at'),
                    'gpu' => DB::table('gpu_samples')->where('server_id', $server->id)->max('sampled_at'),
                    'processes' => DB::table('gpu_process_snapshots')->where('server_id', $server->id)->max('sampled_at'),
                    'services' => DB::table('service_samples')->where('server_id', $server->id)->max('sampled_at'),
                ] : null,
            ],
        ]);
    }

    public function latest(): JsonResponse
    {
        $server = DB::table('telemetry_servers')->orderByDesc('last_seen_at')->first();
        if (! $server) {
            return response()->json(['success' => true, 'data' => null, 'availability' => 'no_samples']);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'server' => $server,
                'system' => DB::table('system_samples')->where('server_id', $server->id)->orderByDesc('sampled_at')->first(),
                'gpus' => DB::table('gpu_inventory as inventory')
                    ->leftJoin('gpu_samples as samples', function ($join): void {
                        $join->on('samples.server_id', '=', 'inventory.server_id')
                            ->on('samples.gpu_uuid', '=', 'inventory.gpu_uuid')
                            ->whereRaw('samples.sampled_at = (select max(latest.sampled_at) from gpu_samples as latest where latest.server_id = inventory.server_id and latest.gpu_uuid = inventory.gpu_uuid)');
                    })
                    ->where('inventory.server_id', $server->id)
                    ->orderBy('inventory.gpu_index')
                    ->get(),
                'services' => DB::table('service_samples')->where('server_id', $server->id)
                    ->where('sampled_at', DB::table('service_samples')->where('server_id', $server->id)->max('sampled_at'))
                    ->orderBy('unit')->get(),
            ],
        ]);
    }

    public function snapshotAt(Request $request): JsonResponse
    {
        $validated = $request->validate(['at' => ['required', 'date']]);
        $selectedAt = CarbonImmutable::parse($validated['at'])->utc();
        $selectedAtSql = $selectedAt->format('Y-m-d H:i:s.u');
        $server = DB::table('telemetry_servers')->orderByDesc('last_seen_at')->first(['id', 'hostname']);
        if (! $server) {
            return response()->json(['success' => true, 'data' => null, 'availability' => 'no_samples']);
        }

        $systemRow = DB::table('system_samples')->where('server_id', $server->id)
            ->where('sampled_at', '<=', $selectedAtSql)->orderByDesc('sampled_at')->first([
                'sampled_at', 'cpu_usage_percent', 'cpu_temperature_c', 'memory_total_bytes', 'memory_used_bytes',
                'memory_available_bytes', 'swap_total_bytes', 'swap_used_bytes', 'load_1', 'load_5', 'load_15',
                'ai_disk_total_bytes', 'ai_disk_used_bytes', 'ai_disk_free_bytes', 'uptime_seconds',
            ]);
        $system = $this->snapshotEntry($systemRow, $selectedAt, 30);

        $latestGpuSamples = DB::table('gpu_samples')->select('server_id', 'gpu_uuid', DB::raw('MAX(sampled_at) as sampled_at'))
            ->where('server_id', $server->id)->where('sampled_at', '<=', $selectedAtSql)->groupBy('server_id', 'gpu_uuid');
        $gpuRows = DB::table('gpu_inventory as inventory')
            ->leftJoinSub($latestGpuSamples, 'latest', function ($join): void {
                $join->on('latest.server_id', '=', 'inventory.server_id')->on('latest.gpu_uuid', '=', 'inventory.gpu_uuid');
            })
            ->leftJoin('gpu_samples as samples', function ($join): void {
                $join->on('samples.server_id', '=', 'latest.server_id')->on('samples.gpu_uuid', '=', 'latest.gpu_uuid')
                    ->on('samples.sampled_at', '=', 'latest.sampled_at');
            })
            ->where('inventory.server_id', $server->id)->orderBy('inventory.gpu_index')
            ->get([
                'inventory.gpu_uuid', 'inventory.gpu_index', 'inventory.name', 'samples.sampled_at',
                'samples.temperature_c', 'samples.gpu_utilization_percent', 'samples.memory_total_bytes',
                'samples.memory_used_bytes', 'samples.memory_free_bytes', 'samples.power_usage_watts', 'samples.pstate',
                'samples.pcie_generation_current', 'samples.pcie_width_current',
            ]);
        $gpus = $gpuRows->map(function ($row) use ($selectedAt): array {
            $sample = $row->sampled_at === null ? null : (object) array_filter((array) $row, static fn ($value, $key) => $key !== 'gpu_uuid' && $key !== 'gpu_index' && $key !== 'name', ARRAY_FILTER_USE_BOTH);

            return [
                'gpu_uuid' => $row->gpu_uuid,
                'gpu_index' => (int) $row->gpu_index,
                'name' => $row->name,
                ...$this->snapshotEntry($sample, $selectedAt, 30),
            ];
        })->all();

        $latestModelSamples = DB::table('model_runtime_samples')->select('server_id', 'model_id', DB::raw('MAX(sampled_at) as sampled_at'))
            ->where('server_id', $server->id)->where('sampled_at', '<=', $selectedAtSql)->groupBy('server_id', 'model_id');
        $modelRows = DB::table('model_inventory as inventory')
            ->leftJoinSub($latestModelSamples, 'latest', function ($join): void {
                $join->on('latest.server_id', '=', 'inventory.server_id')->on('latest.model_id', '=', 'inventory.model_id');
            })
            ->leftJoin('model_runtime_samples as samples', function ($join): void {
                $join->on('samples.server_id', '=', 'latest.server_id')->on('samples.model_id', '=', 'latest.model_id')
                    ->on('samples.sampled_at', '=', 'latest.sampled_at');
            })
            ->where('inventory.server_id', $server->id)->orderBy('inventory.display_name')
            ->get([
                'inventory.model_id', 'inventory.display_name', 'samples.sampled_at', 'samples.status',
                'samples.active_slots', 'samples.context_per_slot', 'samples.requests_processing', 'samples.requests_deferred',
                'samples.prompt_tokens_total', 'samples.prompt_tokens_cached_total', 'samples.decode_tokens_total',
            ]);
        $models = $modelRows->map(function ($row) use ($selectedAt): array {
            $sample = $row->sampled_at === null ? null : (object) array_filter((array) $row, static fn ($value, $key) => $key !== 'model_id' && $key !== 'display_name', ARRAY_FILTER_USE_BOTH);

            return [
                'model_id' => $row->model_id,
                'display_name' => $row->display_name,
                ...$this->snapshotEntry($sample, $selectedAt, 60),
            ];
        })->all();

        $requests = DB::table('llm_requests')->where('server_id', $server->id)->where('started_at', '<=', $selectedAtSql)
            ->where(function ($query) use ($selectedAtSql): void {
                $query->whereNull('finished_at')->orWhere('finished_at', '>', $selectedAtSql);
            })->orderBy('started_at')->limit(101)->get([
                'request_id', 'model_id', 'endpoint', 'client_source', 'client_source_basis', 'status', 'started_at', 'queue_wait_ms',
            ]);
        $requestsTruncated = $requests->count() > 100;

        return response()->json([
            'success' => true,
            'data' => [
                'server' => ['hostname' => $server->hostname],
                'selected_at' => $selectedAt->toIso8601String(),
                'system' => $system,
                'gpus' => $gpus,
                'models' => $models,
                'active_requests' => $requests->take(100)->values(),
            ],
            'meta' => [
                'source' => 'persisted_raw_samples_and_request_lifecycle',
                'rollups_used_as_exact_snapshot' => false,
                'active_requests_truncated' => $requestsTruncated,
                'request_history_note' => 'Показываются сохранённые интервалы запросов; перерывы в источнике событий могут быть неполными.',
            ],
        ]);
    }

    private function snapshotEntry(?object $row, CarbonImmutable $selectedAt, int $maxAgeSeconds): array
    {
        if ($row === null || empty($row->sampled_at)) {
            return ['availability' => 'no_prior_sample', 'sampled_at' => null, 'age_seconds' => null, 'max_age_seconds' => $maxAgeSeconds, 'data' => null];
        }

        $sampledAt = CarbonImmutable::parse($row->sampled_at, 'UTC');
        $ageSeconds = max(0, (int) $sampledAt->diffInSeconds($selectedAt));
        $fresh = $ageSeconds <= $maxAgeSeconds;

        return [
            'availability' => $fresh ? 'available' : 'stale',
            'sampled_at' => $sampledAt->toIso8601String(),
            'age_seconds' => $ageSeconds,
            'max_age_seconds' => $maxAgeSeconds,
            'data' => $fresh ? (array) $row : null,
        ];
    }

    public function systemHistory(Request $request): JsonResponse
    {
        return $this->history($request, 'system_samples', ['cpu_usage_percent', 'cpu_temperature_c', 'cpu_user_percent', 'cpu_system_percent', 'cpu_idle_percent', 'cpu_iowait_percent', 'cpu_steal_percent', 'memory_total_bytes', 'memory_used_bytes', 'memory_available_bytes', 'swap_total_bytes', 'swap_used_bytes', 'swap_in_bytes_total', 'swap_out_bytes_total', 'oom_kill_total', 'thread_count', 'load_1', 'load_5', 'load_15', 'root_disk_total_bytes', 'root_disk_used_bytes', 'root_disk_free_bytes', 'ai_disk_total_bytes', 'ai_disk_used_bytes', 'ai_disk_free_bytes', 'uptime_seconds', 'process_count']);
    }

    public function cpuCoreHistory(Request $request): JsonResponse
    {
        return $this->history($request, 'cpu_core_samples', ['core_index', 'usage_percent', 'frequency_mhz', 'temperature_c'], [], 10000);
    }

    public function networkHistory(Request $request): JsonResponse
    {
        return $this->history($request, 'network_samples', [
            'interface_name', 'rx_bytes_total', 'tx_bytes_total', 'rx_packets_total', 'tx_packets_total',
            'rx_errors_total', 'tx_errors_total', 'rx_dropped_total', 'tx_dropped_total',
        ], [], 10000);
    }

    public function diskHistory(Request $request): JsonResponse
    {
        return $this->history($request, 'disk_samples', [
            'device_name', 'read_bytes_total', 'written_bytes_total', 'read_operations_total',
            'read_time_ms_total', 'write_operations_total', 'write_time_ms_total', 'io_time_ms_total',
        ], [], 10000);
    }

    public function modelRuntimeHistory(Request $request, string $modelId): JsonResponse
    {
        $server = DB::table('telemetry_servers')->orderByDesc('last_seen_at')->first(['id']);
        $exists = $server ? DB::table('model_inventory')->where('server_id', $server->id)->where('model_id', $modelId)->exists() : false;
        if (! $exists) {
            return response()->json(['success' => false, 'error' => 'Модель не найдена в каталоге маршрутизатора.'], 404);
        }

        return $this->history($request, 'model_runtime_samples', [
            'model_id', 'status', 'active_slots', 'context_per_slot', 'prompt_tokens_total',
            'active_prompt_tokens', 'active_prompt_tokens_processed', 'active_prompt_tokens_cached',
            'active_decode_tokens', 'active_output_budget_tokens',
            'prompt_tokens_cached_total', 'decode_tokens_total', 'requests_processing', 'requests_deferred',
            'prompt_seconds_total', 'decode_seconds_total',
        ], ['model_id' => $modelId]);
    }

    public function gpuHistory(Request $request, string $uuid): JsonResponse
    {
        $server = DB::table('telemetry_servers')->orderByDesc('last_seen_at')->first();
        $inventory = $server
            ? DB::table('gpu_inventory')->where('server_id', $server->id)->where('gpu_uuid', $uuid)->first()
            : null;
        if (! $inventory) {
            return response()->json(['success' => false, 'error' => 'GPU не найдена.'], 404);
        }

        return $this->history($request, 'gpu_samples', ['gpu_uuid', 'temperature_c', 'memory_temperature_c', 'hotspot_temperature_c', 'gpu_utilization_percent', 'memory_utilization_percent', 'memory_total_bytes', 'memory_used_bytes', 'memory_free_bytes', 'power_usage_watts', 'power_limit_watts', 'fan_speed_percent', 'graphics_clock_mhz', 'memory_clock_mhz', 'pstate', 'pcie_generation_current', 'pcie_generation_max', 'pcie_width_current', 'pcie_width_max', 'pcie_rx_bytes_total', 'pcie_tx_bytes_total', 'throttle_reasons'], ['gpu_uuid' => $uuid, 'server_id' => $server->id]);
    }

    public function gpuProcesses(Request $request, string $uuid): JsonResponse
    {
        $validated = $request->validate([
            'state' => ['nullable', 'in:active,completed,all'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'cursor' => ['nullable', 'integer', 'min:1'],
        ]);
        $server = DB::table('telemetry_servers')->orderByDesc('last_seen_at')->first();
        $inventory = $server
            ? DB::table('gpu_inventory')->where('server_id', $server->id)->where('gpu_uuid', $uuid)->exists()
            : false;
        if (! $inventory) {
            return response()->json(['success' => false, 'error' => 'GPU не найдена.'], 404);
        }

        $limit = (int) ($validated['limit'] ?? 50);
        $query = DB::table('gpu_process_lifecycles')->where('server_id', $server->id)->where('gpu_uuid', $uuid);
        if (($validated['state'] ?? 'all') === 'active') {
            $query->whereNull('ended_observed_at');
        } elseif (($validated['state'] ?? 'all') === 'completed') {
            $query->whereNotNull('ended_observed_at');
        }
        if (isset($validated['cursor'])) {
            $query->where('id', '<', $validated['cursor']);
        }
        $rows = $query->orderByDesc('id')->limit($limit + 1)->get([
            'id', 'process_key', 'gpu_uuid', 'pid', 'boot_id', 'process_start_ticks', 'identity_confident',
            'process_name', 'service_unit', 'container_id', 'model_id', 'workload_type', 'process_started_at',
            'first_seen_at', 'last_seen_at', 'ended_observed_at', 'peak_vram_bytes',
        ]);
        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit)->values();
        if ($rows->isNotEmpty()) {
            $latestSampleTimes = DB::table('gpu_process_samples')
                ->select('process_lifecycle_id', DB::raw('MAX(sampled_at) AS latest_sampled_at'))
                ->whereIn('process_lifecycle_id', $rows->pluck('id'))
                ->groupBy('process_lifecycle_id');
            $latestSamples = DB::table('gpu_process_samples as samples')
                ->joinSub($latestSampleTimes, 'latest', function ($join): void {
                    $join->on('latest.process_lifecycle_id', '=', 'samples.process_lifecycle_id')
                        ->on('latest.latest_sampled_at', '=', 'samples.sampled_at');
                })
                ->get([
                    'samples.process_lifecycle_id', 'samples.sampled_at',
                    'samples.model_id as last_model_id', 'samples.used_vram_bytes', 'samples.gpu_utilization_percent',
                ])->keyBy('process_lifecycle_id');
            $rows->transform(function (object $process) use ($latestSamples): object {
                $sample = $latestSamples->get($process->id);
                $process->last_model_id = $sample?->last_model_id;
                $process->last_gpu_sampled_at = $sample?->sampled_at;
                $process->last_used_vram_bytes = $sample?->used_vram_bytes;
                $process->last_gpu_utilization_percent = $sample?->gpu_utilization_percent;

                return $process;
            });
        }

        return response()->json([
            'success' => true,
            'data' => $rows,
            'meta' => [
                'count' => $rows->count(),
                'has_more' => $hasMore,
                'next_cursor' => $hasMore ? $rows->last()?->id : null,
                'identity_note' => 'ended_observed_at — последнее наблюдение этого процесса на GPU, не точное время завершения процесса в ОС.',
            ],
        ]);
    }

    public function filesystemsLatest(): JsonResponse
    {
        $server = DB::table('telemetry_servers')->orderByDesc('last_seen_at')->first(['id']);
        if (! $server) {
            return response()->json(['success' => true, 'data' => [], 'availability' => 'no_samples']);
        }
        $latestAt = DB::table('filesystem_samples')->where('server_id', $server->id)->max('sampled_at');
        $rows = $latestAt === null ? collect() : DB::table('filesystem_samples')
            ->where('server_id', $server->id)->where('sampled_at', $latestAt)
            ->orderBy('mount_point')->get([
                'mount_point', 'device_name', 'filesystem_type', 'sampled_at', 'total_bytes', 'used_bytes',
                'available_bytes', 'reserved_bytes', 'usage_percent', 'inodes_total', 'inodes_used', 'inodes_available',
            ]);
        $groups = [];
        foreach ($rows as $row) {
            $identity = implode('|', [
                (string) ($row->device_name ?? ''), (string) ($row->filesystem_type ?? ''),
                (string) ($row->total_bytes ?? ''), (string) ($row->inodes_total ?? ''),
            ]);
            if (! isset($groups[$identity])) {
                $groups[$identity] = (array) $row;
                $groups[$identity]['mount_points'] = [];
            }
            $groups[$identity]['mount_points'][] = $row->mount_point;
            if ($row->mount_point === '/' || strlen($row->mount_point) < strlen((string) $groups[$identity]['mount_point'])) {
                $groups[$identity]['mount_point'] = $row->mount_point;
            }
        }
        $groups = array_values($groups);

        return response()->json(['success' => true, 'data' => $groups, 'meta' => ['sampled_at' => $latestAt, 'count' => count($groups), 'mount_count' => $rows->count()]]);
    }

    public function filesystemHistory(Request $request): JsonResponse
    {
        return $this->history($request, 'filesystem_samples', [
            'mount_point', 'device_name', 'filesystem_type', 'total_bytes', 'used_bytes', 'available_bytes',
            'reserved_bytes', 'usage_percent', 'inodes_total', 'inodes_used', 'inodes_available',
        ], [], 10000);
    }

    public function directorySizesHistory(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'scope' => ['nullable', 'in:model_store,system_journal'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:20000'],
        ]);
        $from = isset($validated['from']) ? CarbonImmutable::parse($validated['from'])->utc() : now('UTC')->subHours(24);
        $to = isset($validated['to']) ? CarbonImmutable::parse($validated['to'])->utc() : now('UTC');
        $limit = (int) ($validated['limit'] ?? 2000);
        $server = DB::table('telemetry_servers')->orderByDesc('last_seen_at')->first(['id']);
        if ($server === null) {
            return response()->json(['success' => true, 'data' => [], 'availability' => 'no_samples']);
        }
        $query = DB::table('directory_size_samples')->where('server_id', $server->id)
            ->whereBetween('sampled_at', [$from->format('Y-m-d H:i:s.u'), $to->format('Y-m-d H:i:s.u')]);
        if (isset($validated['scope'])) {
            $query->where('scope', $validated['scope']);
        }
        $rows = $query->orderBy('sampled_at')->orderBy('scope')->limit($limit + 1)->get([
            'id', 'scope', 'sampled_at', 'size_bytes', 'availability', 'reason_code',
        ]);
        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit)->values();

        return response()->json(['success' => true, 'data' => $rows, 'meta' => [
            'server_id' => $server->id,
            'from_utc' => $from->toIso8601String(),
            'to_utc' => $to->toIso8601String(),
            'count' => $rows->count(),
            'has_more' => $hasMore,
            'resolution_seconds' => max(3600, min(86400, (int) config('telemetry.directory_size_interval_seconds', 43200))),
        ]]);
    }

    public function serviceHistory(Request $request, string $unit): JsonResponse
    {
        $allowed = ['ai-llama-server.service', 'ai-gpu-resource-gate.service', 'ai-gpu-health-monitor.service',
            'ai-comfyui.service', 'ai-vision-api.service', 'docker.service', 'ai-control-center-host-agent.service',
            'ai-audio-api.service', 'ai-embedding-api.service', 'ai-laravel-demo.service', 'mariadb.service'];
        abort_unless(in_array($unit, $allowed, true), 404);

        return $this->history($request, 'service_samples', [
            'unit', 'active_state', 'sub_state', 'restart_count', 'main_pid', 'memory_current_bytes', 'cpu_usage_nsec', 'active_since',
        ], ['unit' => $unit]);
    }

    public function servicesHistory(Request $request): JsonResponse
    {
        return $this->history($request, 'service_samples', [
            'unit', 'active_state', 'sub_state', 'restart_count', 'main_pid', 'memory_current_bytes', 'cpu_usage_nsec', 'active_since',
        ], [], 10000);
    }

    public function serviceTransitions(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'unit' => ['nullable', 'string', 'max:160'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);
        $from = isset($validated['from']) ? CarbonImmutable::parse($validated['from'])->utc() : now('UTC')->subDay();
        $to = isset($validated['to']) ? CarbonImmutable::parse($validated['to'])->utc() : now('UTC');
        $server = DB::table('telemetry_servers')->orderByDesc('last_seen_at')->first(['id']);
        if (! $server) {
            return response()->json(['success' => true, 'data' => [], 'availability' => 'no_samples']);
        }

        $query = DB::table('service_samples')->where('server_id', $server->id)
            ->whereBetween('sampled_at', [$from->format('Y-m-d H:i:s.u'), $to->format('Y-m-d H:i:s.u')]);
        if (isset($validated['unit'])) {
            $query->where('unit', $validated['unit']);
        }
        $samples = $query->orderBy('unit')->orderBy('sampled_at')->limit(10001)->get([
            'unit', 'sampled_at', 'active_state', 'sub_state', 'restart_count',
        ]);
        $truncated = $samples->count() > 10000;
        $samples = $samples->take(10000);
        $previousByUnit = [];
        $events = [];
        foreach ($samples as $sample) {
            $unit = (string) $sample->unit;
            if (! array_key_exists($unit, $previousByUnit)) {
                $previousByUnit[$unit] = DB::table('service_samples')->where('server_id', $server->id)
                    ->where('unit', $unit)->where('sampled_at', '<', $from->format('Y-m-d H:i:s.u'))
                    ->orderByDesc('sampled_at')->first(['sampled_at', 'active_state', 'sub_state', 'restart_count']);
            }
            $previous = $previousByUnit[$unit];
            if ($previous !== null) {
                $sampleGapSeconds = (int) CarbonImmutable::parse($previous->sampled_at, 'UTC')
                    ->diffInSeconds(CarbonImmutable::parse($sample->sampled_at, 'UTC'));
                $stateChanged = $previous->active_state !== $sample->active_state || $previous->sub_state !== $sample->sub_state;
                $restartDelta = $previous->restart_count !== null && $sample->restart_count !== null
                    ? max(0, (int) $sample->restart_count - (int) $previous->restart_count) : 0;
                if ($stateChanged) {
                    $events[] = [
                        'unit' => $unit, 'kind' => 'state_change', 'from_state' => $previous->active_state,
                        'to_state' => $sample->active_state, 'from_sub_state' => $previous->sub_state,
                        'to_sub_state' => $sample->sub_state, 'restart_delta' => $restartDelta,
                        'sample_gap_seconds' => $sampleGapSeconds,
                        'previous_sample_at' => CarbonImmutable::parse($previous->sampled_at, 'UTC')->toIso8601String(),
                        'observed_at' => CarbonImmutable::parse($sample->sampled_at, 'UTC')->toIso8601String(),
                    ];
                } elseif ($restartDelta > 0) {
                    $events[] = [
                        'unit' => $unit, 'kind' => 'restart_count_increase', 'from_state' => $previous->active_state,
                        'to_state' => $sample->active_state, 'from_sub_state' => $previous->sub_state,
                        'to_sub_state' => $sample->sub_state, 'restart_delta' => $restartDelta,
                        'sample_gap_seconds' => $sampleGapSeconds,
                        'previous_sample_at' => CarbonImmutable::parse($previous->sampled_at, 'UTC')->toIso8601String(),
                        'observed_at' => CarbonImmutable::parse($sample->sampled_at, 'UTC')->toIso8601String(),
                    ];
                }
            }
            $previousByUnit[$unit] = $sample;
        }
        usort($events, static fn (array $a, array $b): int => strcmp($b['observed_at'], $a['observed_at']));
        $limit = (int) ($validated['limit'] ?? 100);
        $hasMore = count($events) > $limit;

        return response()->json([
            'success' => true,
            'data' => array_slice($events, 0, $limit),
            'meta' => [
                'source' => 'sampled_service_state_transitions', 'timestamps_are_observation_times' => true,
                'from_utc' => $from->toIso8601String(), 'to_utc' => $to->toIso8601String(),
                'count' => min(count($events), $limit), 'has_more' => $hasMore || $truncated,
                'sample_window_uncertainty' => 'Переход мог произойти между предыдущим и текущим опросом.',
            ],
        ]);
    }

    public function containersLatest(): JsonResponse
    {
        $server = DB::table('telemetry_servers')->orderByDesc('last_seen_at')->first(['id']);
        if (! $server) {
            return response()->json(['success' => true, 'data' => [], 'availability' => 'no_samples']);
        }
        $latestAt = DB::table('container_samples')->where('server_id', $server->id)->max('sampled_at');
        $rows = $latestAt === null ? collect() : DB::table('container_samples')
            ->where('server_id', $server->id)->where('sampled_at', $latestAt)
            ->orderByDesc('memory_current_bytes')->get([
                'container_id', 'sampled_at', 'scope_populated', 'docker_metadata_available', 'docker_name', 'docker_image',
                'docker_state', 'docker_health', 'docker_restart_count', 'docker_started_at',
                'network_rx_bytes_total', 'network_tx_bytes_total', 'network_rx_packets_total', 'network_tx_packets_total',
                'network_rx_errors_total', 'network_tx_errors_total', 'network_rx_dropped_total', 'network_tx_dropped_total',
                'memory_current_bytes', 'memory_limit_bytes',
                'cpu_usage_usec', 'cpu_throttled_usec', 'pids_current', 'pids_limit', 'io_read_bytes_total',
                'io_written_bytes_total', 'io_read_operations_total', 'io_write_operations_total',
            ]);
        $metadataCount = $rows->where('docker_metadata_available', 1)->count();

        return response()->json(['success' => true, 'data' => $rows, 'meta' => [
            'sampled_at' => $latestAt, 'count' => $rows->count(), 'source' => 'read-only cgroup v2 systemd scopes',
            'docker_metadata_available' => $metadataCount > 0,
            'docker_metadata_count' => $metadataCount,
            'docker_metadata_coverage' => $rows->isEmpty() ? null : round($metadataCount / $rows->count(), 4),
        ]]);
    }

    public function containersHistory(Request $request): JsonResponse
    {
        return $this->history($request, 'container_samples', [
            'container_id', 'scope_populated', 'docker_metadata_available', 'docker_name', 'docker_image', 'docker_state', 'docker_health',
            'docker_restart_count', 'docker_started_at', 'network_rx_bytes_total', 'network_tx_bytes_total',
            'network_rx_packets_total', 'network_tx_packets_total', 'network_rx_errors_total', 'network_tx_errors_total',
            'network_rx_dropped_total', 'network_tx_dropped_total',
            'memory_current_bytes', 'memory_limit_bytes', 'cpu_usage_usec',
            'cpu_user_usec', 'cpu_system_usec', 'cpu_nr_periods', 'cpu_nr_throttled', 'cpu_throttled_usec',
            'pids_current', 'pids_limit', 'io_read_bytes_total', 'io_written_bytes_total',
            'io_read_operations_total', 'io_write_operations_total',
        ], [], 10000);
    }

    public function containerTransitions(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);
        $server = DB::table('telemetry_servers')->orderByDesc('last_seen_at')->first(['id']);
        if (! $server) {
            return response()->json(['success' => true, 'data' => [], 'availability' => 'no_samples']);
        }

        $from = isset($validated['from']) ? CarbonImmutable::parse($validated['from'])->utc() : now('UTC')->subDay();
        $to = isset($validated['to']) ? CarbonImmutable::parse($validated['to'])->utc() : now('UTC');
        $limit = (int) ($validated['limit'] ?? 200);
        $rows = DB::table('container_scope_events')->where('server_id', $server->id)
            ->whereBetween('observed_at', [$from->format('Y-m-d H:i:s.u'), $to->format('Y-m-d H:i:s.u')])
            ->orderBy('observed_at')->orderBy('id')->limit($limit + 1)
            ->get([
                'container_id', 'event_type', 'previous_sampled_at', 'observed_at', 'sample_gap_seconds',
                'previous_scope_populated', 'scope_populated',
            ]);
        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit)->values();

        return response()->json([
            'success' => true,
            'data' => $rows,
            'meta' => [
                'from_utc' => $from->toIso8601String(),
                'to_utc' => $to->toIso8601String(),
                'count' => $rows->count(),
                'has_more' => $hasMore,
                'source' => 'complete_read_only_cgroup_v2_snapshots',
                'timestamps_are_detection_intervals' => true,
                'scope_events_are_docker_lifecycle_proof' => false,
                'max_compared_sample_gap_seconds' => 45,
            ],
        ]);
    }

    public function gpuProcessHistory(Request $request, int $lifecycleId): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:2000'],
        ]);
        $server = DB::table('telemetry_servers')->orderByDesc('last_seen_at')->first();
        $lifecycle = $server
            ? DB::table('gpu_process_lifecycles')->where('server_id', $server->id)->where('id', $lifecycleId)->first(['id'])
            : null;
        if (! $lifecycle) {
            return response()->json(['success' => false, 'error' => 'Жизненный цикл GPU-процесса не найден.'], 404);
        }
        $from = isset($validated['from']) ? CarbonImmutable::parse($validated['from'])->utc() : now('UTC')->subHours(1);
        $to = isset($validated['to']) ? CarbonImmutable::parse($validated['to'])->utc() : now('UTC');
        $limit = (int) ($validated['limit'] ?? 1000);
        $rows = DB::table('gpu_process_samples')->where('process_lifecycle_id', $lifecycleId)
            ->whereBetween('sampled_at', [$from->format('Y-m-d H:i:s.u'), $to->format('Y-m-d H:i:s.u')])
            ->orderBy('sampled_at')->limit($limit + 1)->get(['id', 'sampled_at', 'model_id', 'used_vram_bytes', 'gpu_utilization_percent']);
        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit)->values();

        return response()->json([
            'success' => true,
            'data' => $rows,
            'meta' => [
                'from_utc' => $from->toIso8601String(),
                'to_utc' => $to->toIso8601String(),
                'count' => $rows->count(),
                'has_more' => $hasMore,
                'next_cursor' => $hasMore ? $rows->last()?->id : null,
                'resolution_seconds' => 10,
            ],
        ]);
    }

    public function allGpuHistory(Request $request): JsonResponse
    {
        $gpuCount = max(1, (int) DB::table('gpu_inventory')->count());

        return $this->history(
            $request,
            'gpu_samples',
            ['gpu_uuid', 'temperature_c', 'gpu_utilization_percent', 'memory_total_bytes', 'memory_used_bytes', 'power_usage_watts'],
            [],
            min(10000, $gpuCount * 1000),
        );
    }

    private function history(Request $request, string $table, array $columns, array $filters = [], int $absoluteLimit = 2000): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'cursor' => ['nullable', 'integer', 'min:0'],
        ]);
        $from = isset($validated['from']) ? CarbonImmutable::parse($validated['from'])->utc() : now('UTC')->subHours(1);
        $to = isset($validated['to']) ? CarbonImmutable::parse($validated['to'])->utc() : now('UTC');
        $requestedLimit = (int) ($validated['limit'] ?? 1000);
        $durationSeconds = max(0, $to->getTimestamp() - $from->getTimestamp());
        $limit = ($table === 'gpu_samples' && $filters === [])
            ? min($absoluteLimit, $requestedLimit * max(1, intdiv($absoluteLimit, 1000)))
            : min($requestedLimit, $absoluteLimit);
        $server = DB::table('telemetry_servers')->orderByDesc('last_seen_at')->first();
        if (! $server) {
            return response()->json(['success' => true, 'data' => [], 'availability' => 'no_samples']);
        }

        $entityColumn = match ($table) {
            'cpu_core_samples' => 'core_index',
            'network_samples' => 'interface_name',
            'disk_samples' => 'device_name',
            'filesystem_samples' => 'mount_point',
            'service_samples' => 'unit',
            'container_samples' => 'container_id',
            'model_runtime_samples' => 'model_id',
            default => null,
        };
        if ($entityColumn !== null) {
            $entityCount = (int) DB::table($table)->where('server_id', $server->id)->distinct()->count($entityColumn);
            $limit = min($absoluteLimit, $requestedLimit * max(1, $entityCount));
        }

        $rollupSeconds = $this->rollupResolution($durationSeconds);
        if ($rollupSeconds !== null) {
            return $this->rollupHistory($request, $table, $columns, $filters, $limit, $server->id, $from, $to, $rollupSeconds);
        }

        $query = DB::table($table)
            ->where('server_id', $server->id)
            ->whereBetween('sampled_at', [$from->format('Y-m-d H:i:s.u'), $to->format('Y-m-d H:i:s.u')]);
        foreach ($filters as $column => $value) {
            $query->where($column, $value);
        }
        if (isset($validated['cursor'])) {
            $query->where('id', '>', $validated['cursor']);
        }
        $rows = $query->select(array_merge(['id', 'sampled_at'], $columns))
            ->orderBy('sampled_at')->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit)->values();

        return response()->json([
            'success' => true,
            'data' => $rows,
            'meta' => [
                'server_id' => $server->id,
                'from_utc' => $from->toIso8601String(),
                'to_utc' => $to->toIso8601String(),
                'count' => $rows->count(),
                'has_more' => $hasMore,
                'next_cursor' => $hasMore ? $rows->last()?->id : null,
                'truncated' => $hasMore,
                'resolution_seconds' => 5,
                'aggregation' => 'raw',
            ],
        ]);
    }

    private function rollupResolution(int $durationSeconds): ?int
    {
        return match (true) {
            $durationSeconds <= 3600 => null,
            $durationSeconds <= 6 * 3600 => 60,
            $durationSeconds <= 7 * 86400 => 900,
            $durationSeconds <= 30 * 86400 => 3600,
            default => 86400,
        };
    }

    private function rollupHistory(
        Request $request,
        string $table,
        array $columns,
        array $filters,
        int $limit,
        string $serverId,
        CarbonImmutable $from,
        CarbonImmutable $to,
        int $bucketSeconds,
    ): JsonResponse {
        $source = match ($table) {
            'system_samples' => 'system',
            'gpu_samples' => 'gpu',
            'cpu_core_samples' => 'cpu_core',
            'network_samples' => 'network',
            'disk_samples' => 'disk',
            'filesystem_samples' => 'filesystem',
            'service_samples' => 'service',
            'container_samples' => 'container',
            'model_runtime_samples' => 'model',
            default => throw new \LogicException('Unsupported telemetry rollup source.'),
        };
        $fromBucket = CarbonImmutable::createFromTimestampUTC((int) floor($from->getTimestamp() / $bucketSeconds) * $bucketSeconds);
        $toBucket = CarbonImmutable::createFromTimestampUTC((int) floor($to->getTimestamp() / $bucketSeconds) * $bucketSeconds);
        $query = DB::table('telemetry_rollups')
            ->where('server_id', $serverId)
            ->where('source', $source)
            ->where('bucket_seconds', $bucketSeconds)
            ->whereBetween('bucket_at', [$fromBucket->format('Y-m-d H:i:s'), $toBucket->format('Y-m-d H:i:s')]);

        foreach ($filters as $column => $value) {
            if ($column === 'gpu_uuid' || $column === 'model_id' || $column === 'unit' || $column === 'container_id') {
                $query->where('entity_id', $value);
            }
        }
        if ($request->query('cursor') !== null) {
            $query->where('id', '>', (int) $request->query('cursor'));
        }

        $rows = $query->orderBy('bucket_at')->limit($limit + 1)->get([
            'id', 'server_id', 'source', 'entity_id', 'bucket_at', 'bucket_seconds', 'sample_count', 'metrics',
        ]);
        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit)->values();
        $data = $rows->map(function (object $row) use ($columns): array {
            $statistics = json_decode((string) $row->metrics, true) ?: [];
            $point = [
                'id' => (int) $row->id,
                'sampled_at' => CarbonImmutable::parse($row->bucket_at, 'UTC')->toIso8601String(),
                'sample_count' => (int) $row->sample_count,
                'bucket_seconds' => (int) $row->bucket_seconds,
            ];
            if ($row->source === 'gpu') {
                $point['gpu_uuid'] = $row->entity_id;
            } elseif ($row->source === 'cpu_core') {
                $point['core_index'] = (int) $row->entity_id;
            } elseif ($row->source === 'network') {
                $point['interface_name'] = $row->entity_id;
            } elseif ($row->source === 'disk') {
                $point['device_name'] = $row->entity_id;
            } elseif ($row->source === 'filesystem') {
                $point['mount_point'] = $row->entity_id;
            } elseif ($row->source === 'service') {
                $point['unit'] = $row->entity_id;
            } elseif ($row->source === 'container') {
                $point['container_id'] = $row->entity_id;
            } elseif ($row->source === 'model') {
                $point['model_id'] = $row->entity_id;
            }
            foreach ($columns as $column) {
                if ($column === 'gpu_uuid' || $column === 'model_id' || $column === 'status' || $column === 'active_state' || $column === 'scope_populated') {
                    continue;
                }
                if (! isset($statistics[$column]) || ! is_array($statistics[$column])) {
                    if ($row->source === 'model') {
                        $point[$column] = null;
                        if (str_ends_with($column, '_total')) {
                            $point[$column.'_first'] = null;
                            $point[$column.'_last'] = null;
                            $point[$column.'_delta'] = null;
                            $point[$column.'_counter_resets'] = null;
                        }
                    }

                    continue;
                }
                $stat = $statistics[$column];
                if (array_key_exists('sum', $stat) && (int) ($stat['count'] ?? 0) > 0) {
                    $point[$column] = (float) $stat['sum'] / (int) $stat['count'];
                    $point[$column.'_min'] = (float) $stat['min'];
                    $point[$column.'_max'] = (float) $stat['max'];
                } elseif (array_key_exists('delta', $stat)) {
                    $point[$column.'_first'] = $stat['first'] ?? null;
                    $point[$column.'_last'] = $stat['last'] ?? null;
                    $point[$column.'_delta'] = (int) ($stat['resets'] ?? 0) === 0 ? (float) $stat['delta'] : null;
                    $point[$column.'_counter_resets'] = (int) ($stat['resets'] ?? 0);
                }
            }
            if ($row->source === 'model') {
                $statusObservations = [];
                foreach ($statistics as $metric => $stat) {
                    if (str_starts_with($metric, 'status:') && is_array($stat)) {
                        $status = substr($metric, strlen('status:'));
                        $count = (int) ($stat['sum'] ?? 0);
                        if ($status !== '' && $count > 0) {
                            $statusObservations[$status] = $count;
                        }
                    }
                }
                $point['status_observations'] = (object) $statusObservations;
                $point['status_observation_count'] = array_sum($statusObservations);
            }
            if ($row->source === 'gpu') {
                $pstateObservations = [];
                foreach ($statistics as $metric => $stat) {
                    if (str_starts_with($metric, 'pstate:') && is_array($stat)) {
                        $state = strtoupper(substr($metric, strlen('pstate:')));
                        $count = (int) ($stat['sum'] ?? 0);
                        if ($state !== '' && $count > 0) {
                            $pstateObservations[$state] = $count;
                        }
                    }
                }
                $point['pstate_observations'] = (object) $pstateObservations;
                $point['pstate_observation_count'] = array_sum($pstateObservations);
            }
            if ($row->source === 'service') {
                $states = [];
                foreach ($statistics as $metric => $stat) {
                    if (str_starts_with($metric, 'active_state:') && is_array($stat)) {
                        $states[substr($metric, strlen('active_state:'))] = (int) ($stat['sum'] ?? 0);
                    }
                }
                if ($states !== []) {
                    arsort($states);
                    $point['active_state'] = array_key_first($states);
                }
            }
            if ($row->source === 'container') {
                $states = [];
                foreach ($statistics as $metric => $stat) {
                    if (str_starts_with($metric, 'scope_populated:') && is_array($stat)) {
                        $states[substr($metric, strlen('scope_populated:'))] = (int) ($stat['sum'] ?? 0);
                    }
                }
                if ($states !== []) {
                    arsort($states);
                    $point['scope_populated'] = array_key_first($states) === '1';
                }
            }

            return $point;
        })->all();

        return response()->json([
            'success' => true,
            'data' => $data,
            'meta' => [
                'server_id' => $serverId,
                'from_utc' => $from->toIso8601String(),
                'to_utc' => $to->toIso8601String(),
                'count' => count($data),
                'has_more' => $hasMore,
                'next_cursor' => $hasMore ? ($rows->last()?->id) : null,
                'truncated' => $hasMore,
                'resolution_seconds' => $bucketSeconds,
                'aggregation' => 'rollup',
            ],
        ]);
    }
}
