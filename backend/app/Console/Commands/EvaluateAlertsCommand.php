<?php

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class EvaluateAlertsCommand extends Command
{
    protected $signature = 'alerts:evaluate {--once : Evaluate one snapshot and exit}';

    protected $description = 'Evaluate monitoring-only alert rules against fresh persisted telemetry.';

    private const SERVICE_UNITS = [
        'ai-llama-server.service', 'ai-gpu-resource-gate.service', 'ai-gpu-health-monitor.service',
        'ai-comfyui.service', 'ai-vision-api.service', 'ai-control-center-host-agent.service', 'docker.service',
        'ai-audio-api.service', 'ai-embedding-api.service', 'ai-laravel-demo.service', 'mariadb.service',
    ];

    public function handle(): int
    {
        $once = (bool) $this->option('once');
        do {
            try {
                $this->evaluate();
            } catch (Throwable $exception) {
                Log::error('Alert evaluator failed.', ['exception_class' => $exception::class]);
                $this->error('Alert evaluation failed; no system or GPU settings were changed.');

                return self::FAILURE;
            }
            if ($once) {
                return self::SUCCESS;
            }
            sleep(30);
        } while (true);
    }

    private function evaluate(): void
    {
        $now = CarbonImmutable::now('UTC');
        $server = DB::table('telemetry_servers')->orderByDesc('last_seen_at')->first(['id', 'last_seen_at']);
        if ($server === null) {
            return;
        }

        $rules = DB::table('alert_rules')->where('enabled', true)->where('supported', true)->get()->keyBy('rule_key');
        $metrics = $this->snapshot((string) $server->id, $now);
        foreach ($rules as $rule) {
            foreach ($metrics[$rule->rule_key] ?? [] as $observation) {
                $this->applyObservation((string) $server->id, $rule, $observation, $now);
            }
        }
    }

    private function snapshot(string $serverId, CarbonImmutable $now): array
    {
        $metrics = [];
        $system = DB::table('system_samples')->where('server_id', $serverId)
            ->where('sampled_at', '>=', $now->subSeconds(45)->format('Y-m-d H:i:s.u'))
            ->orderByDesc('sampled_at')->first();
        if ($system !== null) {
            foreach ([
                'cpu_temperature' => ['cpu_temperature_c', '°C'],
                'memory_available' => ['memory_available_bytes', 'байт'],
                'ai_disk_free' => ['ai_disk_free_bytes', 'байт'],
            ] as $key => [$column, $unit]) {
                if ($system->{$column} !== null) {
                    $metrics[$key][] = ['entity' => 'server', 'value' => (float) $system->{$column}, 'unit' => $unit, 'state' => null, 'observed_at' => $system->sampled_at];
                }
            }
            if ((int) $system->swap_total_bytes > 0) {
                $metrics['swap_pressure'][] = [
                    'entity' => 'server', 'value' => 100 * (int) $system->swap_used_bytes / (int) $system->swap_total_bytes,
                    'unit' => '%', 'state' => null, 'observed_at' => $system->sampled_at,
                ];
            }
            if ($system->oom_kill_total !== null) {
                $currentOomCount = (float) $system->oom_kill_total;
                $previousOomCount = DB::table('alert_rule_states as state')
                    ->join('alert_rules as rule', 'rule.id', '=', 'state.alert_rule_id')
                    ->where('state.server_id', $serverId)->where('rule.rule_key', 'host_oom')
                    ->where('state.entity_key', 'server')->value('state.last_value');
                $newOomKills = $previousOomCount === null ? 0 : max(0, $currentOomCount - (float) $previousOomCount);
                $metrics['host_oom'][] = [
                    'entity' => 'server', 'value' => $currentOomCount, 'unit' => 'events',
                    'state' => $newOomKills > 0 ? 'new_oom_kills='.$newOomKills : null,
                    'severity' => $newOomKills > 0 ? 'critical' : null,
                    'observed_at' => $system->sampled_at,
                ];
            }
        }

        $latestGpuSamples = DB::table('gpu_samples')->selectRaw('gpu_uuid, MAX(sampled_at) AS latest_at')
            ->where('server_id', $serverId)->groupBy('gpu_uuid');
        $gpuRows = DB::table('gpu_inventory as inventory')
            ->leftJoinSub($latestGpuSamples, 'latest', function ($join): void {
                $join->on('latest.gpu_uuid', '=', 'inventory.gpu_uuid');
            })
            ->leftJoin('gpu_samples as sample', function ($join): void {
                $join->on('sample.server_id', '=', 'inventory.server_id')->on('sample.gpu_uuid', '=', 'inventory.gpu_uuid')->on('sample.sampled_at', '=', 'latest.latest_at');
            })
            ->where('inventory.server_id', $serverId)
            ->where(function ($query) use ($now): void {
                $query->whereNull('sample.id')->orWhere('sample.sampled_at', '>=', $now->subSeconds(45)->format('Y-m-d H:i:s.u'));
            })
            ->select(['inventory.gpu_uuid', 'inventory.gpu_index', 'sample.temperature_c', 'sample.memory_free_bytes', 'sample.sampled_at'])
            ->get();
        foreach ($gpuRows as $gpu) {
            $entity = 'gpu:'.$gpu->gpu_uuid;
            $observedAt = $gpu->sampled_at;
            if ($gpu->temperature_c !== null) {
                $metrics['gpu_temperature'][] = ['entity' => $entity, 'value' => (float) $gpu->temperature_c, 'unit' => '°C', 'state' => (string) $gpu->gpu_index, 'observed_at' => $observedAt];
            }
            if ($gpu->memory_free_bytes !== null) {
                $metrics['gpu_vram_free'][] = ['entity' => $entity, 'value' => (float) $gpu->memory_free_bytes, 'unit' => 'байт', 'state' => (string) $gpu->gpu_index, 'observed_at' => $observedAt];
            }
        }

        $health = DB::table('telemetry_collector_health')->where('server_id', $serverId)->first();
        $collectorSeenAt = $health?->last_success_at ?? DB::table('telemetry_servers')->where('id', $serverId)->value('last_seen_at');
        if ($collectorSeenAt !== null) {
            $metrics['collector_stale'][] = [
                'entity' => 'collector', 'value' => (float) max(0, CarbonImmutable::parse($collectorSeenAt, 'UTC')->diffInSeconds($now)),
                'unit' => 'с', 'state' => (string) ($health?->status ?? 'unknown'), 'observed_at' => $collectorSeenAt,
            ];
        }

        $latestServiceTimes = DB::table('service_samples')->selectRaw('unit, MAX(sampled_at) AS latest_at')
            ->where('server_id', $serverId)->groupBy('unit');
        $latestServices = DB::table('service_samples as current')
            ->joinSub($latestServiceTimes, 'latest', function ($join): void {
                $join->on('current.unit', '=', 'latest.unit')->on('current.sampled_at', '=', 'latest.latest_at');
            })->where('current.server_id', $serverId)->whereIn('current.unit', self::SERVICE_UNITS)
            ->where('current.sampled_at', '>=', $now->subMinutes(2)->format('Y-m-d H:i:s.u'))
            ->get(['current.unit', 'current.active_state', 'current.sampled_at']);
        foreach ($latestServices as $service) {
            if ($service->active_state !== null) {
                $metrics['service_unavailable'][] = [
                    'entity' => 'service:'.$service->unit, 'value' => $service->active_state === 'active' ? 1 : 0,
                    'unit' => 'state', 'state' => (string) $service->active_state, 'observed_at' => $service->sampled_at,
                ];
            }
        }

        foreach (DB::table('model_inventory')->where('server_id', $serverId)->where('status', 'load_error')
            ->where('last_seen_at', '>=', $now->subMinutes(2)->format('Y-m-d H:i:s.u'))
            ->get(['model_id', 'status', 'last_seen_at']) as $model) {
            $metrics['model_load_error'][] = [
                'entity' => 'model:'.$model->model_id, 'value' => 1, 'unit' => 'state', 'state' => (string) $model->status, 'observed_at' => $model->last_seen_at,
            ];
        }

        $slowRequestRows = DB::table('llm_requests')->where('server_id', $serverId)
            ->whereIn('status', ['completed', 'error', 'cancelled'])
            ->whereNotNull('backend_first_output_ms')
            ->where('finished_at', '>=', $now->subMinutes(2)->format('Y-m-d H:i:s.u'))
            ->orderByDesc('finished_at')->limit(500)
            ->get(['request_id', 'backend_first_output_ms', 'finished_at']);
        $slowRequestEntities = [];
        foreach ($slowRequestRows as $request) {
            $entity = 'request:'.$request->request_id;
            $slowRequestEntities[] = $entity;
            $metrics['llm_backend_first_output'][] = [
                'entity' => $entity,
                'value' => (float) $request->backend_first_output_ms,
                'unit' => 'ms_after_gpu_lease',
                'state' => 'backend_first_output_after_gpu_lease',
                'observed_at' => $request->finished_at,
            ];
        }
        $queueWaitRows = DB::table('llm_requests')->where('server_id', $serverId)
            ->whereIn('status', ['completed', 'error', 'cancelled'])
            ->whereNotNull('queue_wait_ms')
            ->where('finished_at', '>=', $now->subMinutes(2)->format('Y-m-d H:i:s.u'))
            ->orderByDesc('finished_at')->limit(500)
            ->get(['request_id', 'queue_wait_ms', 'finished_at']);
        $queueWaitEntities = [];
        foreach ($queueWaitRows as $request) {
            $entity = 'request:'.$request->request_id;
            $queueWaitEntities[] = $entity;
            $metrics['llm_gpu_queue_wait'][] = [
                'entity' => $entity,
                'value' => (float) $request->queue_wait_ms,
                'unit' => 'ms_before_gpu_lease',
                'state' => 'gpu_queue_wait_before_lease',
                'observed_at' => $request->finished_at,
            ];
        }
        $activeQueueWaitStates = DB::table('alert_rule_states as state')
            ->join('alert_rules as rule', 'rule.id', '=', 'state.alert_rule_id')
            ->where('state.server_id', $serverId)->where('rule.rule_key', 'llm_gpu_queue_wait')
            ->whereNotNull('state.active_incident_id')->get(['state.entity_key']);
        foreach ($activeQueueWaitStates as $state) {
            if (! in_array($state->entity_key, $queueWaitEntities, true)) {
                $metrics['llm_gpu_queue_wait'][] = [
                    'entity' => $state->entity_key, 'value' => 0, 'unit' => 'ms_before_gpu_lease',
                    'state' => null, 'observed_at' => $now->format('Y-m-d H:i:s.u'),
                ];
            }
        }

        $activeSlowRequestStates = DB::table('alert_rule_states as state')
            ->join('alert_rules as rule', 'rule.id', '=', 'state.alert_rule_id')
            ->where('state.server_id', $serverId)->where('rule.rule_key', 'llm_backend_first_output')
            ->whereNotNull('state.active_incident_id')->get(['state.entity_key']);
        foreach ($activeSlowRequestStates as $state) {
            if (! in_array($state->entity_key, $slowRequestEntities, true)) {
                $metrics['llm_backend_first_output'][] = [
                    'entity' => $state->entity_key, 'value' => 0, 'unit' => 'ms_after_gpu_lease',
                    'state' => null, 'observed_at' => $now->format('Y-m-d H:i:s.u'),
                ];
            }
        }

        $recentRequestErrors = DB::table('llm_requests')->where('server_id', $serverId)->where('status', 'error')
            ->where('finished_at', '>=', $now->subMinutes(5)->format('Y-m-d H:i:s.u'))
            ->orderByDesc('finished_at')->limit(1000)->get(['model_id', 'finished_at']);
        $errorsByModel = [];
        foreach ($recentRequestErrors as $requestError) {
            $modelId = is_string($requestError->model_id) && preg_match('/\A[A-Za-z0-9._:-]{1,191}\z/', $requestError->model_id)
                ? $requestError->model_id : 'unknown';
            $entity = 'model:'.$modelId;
            $errorsByModel[$entity] ??= ['count' => 0, 'observed_at' => $requestError->finished_at];
            $errorsByModel[$entity]['count']++;
            if ($requestError->finished_at > $errorsByModel[$entity]['observed_at']) {
                $errorsByModel[$entity]['observed_at'] = $requestError->finished_at;
            }
        }
        foreach ($errorsByModel as $entity => $errors) {
            $metrics['llm_request_error_spike'][] = [
                'entity' => $entity, 'value' => (float) $errors['count'], 'unit' => 'errors_5m',
                'state' => 'normalized_errors_5m', 'observed_at' => $errors['observed_at'],
            ];
        }
        $cudaOomByModel = [];
        foreach (DB::table('llm_requests')->where('server_id', $serverId)->where('status', 'error')
            ->where('error_code', 'cuda_oom')
            ->where('finished_at', '>=', $now->subMinutes(5)->format('Y-m-d H:i:s.u'))
            ->orderByDesc('finished_at')->limit(1000)->get(['model_id', 'finished_at']) as $requestError) {
            $modelId = is_string($requestError->model_id) && preg_match('/\A[A-Za-z0-9._:-]{1,191}\z/', $requestError->model_id)
                ? $requestError->model_id : 'unknown';
            $entity = 'model:'.$modelId;
            $cudaOomByModel[$entity] ??= ['count' => 0, 'observed_at' => $requestError->finished_at];
            $cudaOomByModel[$entity]['count']++;
            if ($requestError->finished_at > $cudaOomByModel[$entity]['observed_at']) {
                $cudaOomByModel[$entity]['observed_at'] = $requestError->finished_at;
            }
        }
        foreach ($cudaOomByModel as $entity => $events) {
            $metrics['cuda_oom'][] = [
                'entity' => $entity, 'value' => (float) $events['count'], 'unit' => 'cuda_oom_events_5m',
                'state' => 'normalized_cuda_oom', 'severity' => 'critical', 'observed_at' => $events['observed_at'],
            ];
        }
        $activeCudaOomStates = DB::table('alert_rule_states as state')
            ->join('alert_rules as rule', 'rule.id', '=', 'state.alert_rule_id')
            ->where('state.server_id', $serverId)->where('rule.rule_key', 'cuda_oom')
            ->whereNotNull('state.active_incident_id')->get(['state.entity_key']);
        foreach ($activeCudaOomStates as $state) {
            if (! array_key_exists($state->entity_key, $cudaOomByModel)) {
                $metrics['cuda_oom'][] = [
                    'entity' => $state->entity_key, 'value' => 0, 'unit' => 'cuda_oom_events_5m',
                    'state' => null, 'observed_at' => $now->format('Y-m-d H:i:s.u'),
                ];
            }
        }
        $activeRequestErrorStates = DB::table('alert_rule_states as state')
            ->join('alert_rules as rule', 'rule.id', '=', 'state.alert_rule_id')
            ->where('state.server_id', $serverId)->where('rule.rule_key', 'llm_request_error_spike')
            ->whereNotNull('state.active_incident_id')->get(['state.entity_key']);
        foreach ($activeRequestErrorStates as $state) {
            if (! array_key_exists($state->entity_key, $errorsByModel)) {
                $metrics['llm_request_error_spike'][] = [
                    'entity' => $state->entity_key, 'value' => 0, 'unit' => 'errors_5m',
                    'state' => null, 'observed_at' => $now->format('Y-m-d H:i:s.u'),
                ];
            }
        }

        $kernelObservations = [];
        foreach (DB::table('journal_events')->where('server_id', $serverId)->where('source_unit', 'kernel')
            ->where('occurred_at', '>=', $now->subMinutes(2)->format('Y-m-d H:i:s.u'))
            ->orderByDesc('occurred_at')->get(['event_code', 'severity', 'occurred_at']) as $event) {
            $ruleKey = str_starts_with($event->event_code, 'nvidia.xid.') ? 'nvidia_xid'
                : (str_starts_with($event->event_code, 'pcie.aer.') ? 'pcie_aer' : null);
            if ($ruleKey === null) {
                continue;
            }
            $entity = 'kernel:'.$event->event_code;
            $severity = $event->severity === 'warning' ? 'warning' : 'critical';
            $existing = $kernelObservations[$ruleKey][$entity] ?? null;
            if ($existing === null || ($severity === 'critical' && $existing['severity'] !== 'critical')) {
                $kernelObservations[$ruleKey][$entity] = [
                    'entity' => $entity, 'value' => 1, 'unit' => 'event', 'state' => $event->event_code,
                    'severity' => $severity, 'observed_at' => $event->occurred_at,
                ];
            }
        }
        foreach ($kernelObservations as $ruleKey => $observations) {
            $metrics[$ruleKey] = array_values($observations);
        }

        $activeKernelStates = DB::table('alert_rule_states as state')
            ->join('alert_rules as rule', 'rule.id', '=', 'state.alert_rule_id')
            ->where('state.server_id', $serverId)->whereNotNull('state.active_incident_id')
            ->whereIn('rule.rule_key', ['nvidia_xid', 'pcie_aer'])
            ->get(['rule.rule_key', 'state.entity_key']);
        foreach ($activeKernelStates as $state) {
            $seen = array_column($metrics[$state->rule_key] ?? [], 'entity');
            if (! in_array($state->entity_key, $seen, true)) {
                $metrics[$state->rule_key][] = [
                    'entity' => $state->entity_key, 'value' => 0, 'unit' => 'event', 'state' => null,
                    'severity' => null, 'observed_at' => $now->format('Y-m-d H:i:s.u'),
                ];
            }
        }

        $knownGpuCount = DB::table('gpu_inventory')->where('server_id', $serverId)->count();
        $freshGpuCount = DB::table('gpu_samples')->where('server_id', $serverId)
            ->where('sampled_at', '>=', $now->subSeconds(45)->format('Y-m-d H:i:s.u'))
            ->distinct()->count('gpu_uuid');
        if ($system !== null && $knownGpuCount > $freshGpuCount) {
            $fresh = DB::table('gpu_inventory as inventory')->leftJoin('gpu_samples as sample', function ($join): void {
                $join->on('sample.server_id', '=', 'inventory.server_id')->on('sample.gpu_uuid', '=', 'inventory.gpu_uuid');
            })->where('inventory.server_id', $serverId)->whereNotExists(function ($query) use ($serverId, $now): void {
                $query->selectRaw('1')->from('gpu_samples as recent')->whereColumn('recent.gpu_uuid', 'inventory.gpu_uuid')
                    ->where('recent.server_id', $serverId)->where('recent.sampled_at', '>=', $now->subSeconds(45)->format('Y-m-d H:i:s.u'));
            })->get(['inventory.gpu_uuid', 'inventory.gpu_index']);
            foreach ($fresh as $gpu) {
                $metrics['gpu_missing'][] = ['entity' => 'gpu:'.$gpu->gpu_uuid, 'value' => 0, 'unit' => 'state', 'state' => (string) $gpu->gpu_index, 'observed_at' => $now->format('Y-m-d H:i:s.u')];
            }
        }

        return $metrics;
    }

    private function applyObservation(string $serverId, object $rule, array $observation, CarbonImmutable $now): void
    {
        DB::transaction(function () use ($serverId, $rule, $observation, $now): void {
            $state = DB::table('alert_rule_states')->where('server_id', $serverId)
                ->where('alert_rule_id', $rule->id)->where('entity_key', $observation['entity'])->lockForUpdate()->first();
            $stateId = $state?->id;
            $active = $state?->active_incident_id
                ? DB::table('alert_incidents')->where('id', $state->active_incident_id)->where('status', 'active')->first()
                : null;
            $incidentId = $active?->id;
            $severity = $this->severity($rule, $observation, $active?->severity);
            $candidateSeverity = $state?->candidate_severity;
            $candidateSince = $state?->candidate_since ? CarbonImmutable::parse($state->candidate_since, 'UTC') : null;
            $recoveringSince = $state?->recovering_since ? CarbonImmutable::parse($state->recovering_since, 'UTC') : null;
            $sourceState = isset($observation['state']) ? substr((string) $observation['state'], 0, 48) : null;
            $nowText = $now->format('Y-m-d H:i:s.u');

            if ($severity !== null) {
                $recoveringSince = null;
                if ($candidateSeverity !== $severity || $candidateSince === null) {
                    $candidateSeverity = $severity;
                    $candidateSince = $now;
                }
                if ($candidateSince->diffInSeconds($now) >= (int) $rule->hold_seconds) {
                    $threshold = $severity === 'critical' ? $rule->critical_threshold : $rule->warning_threshold;
                    if ($active === null) {
                        $fingerprint = hash('sha256', $serverId.'|'.$rule->rule_key.'|'.$observation['entity'].'|'.$candidateSince->format('Y-m-d H:i:s.u'));
                        $incidentId = (int) DB::table('alert_incidents')->insertGetId([
                            'server_id' => $serverId, 'alert_rule_id' => $rule->id, 'fingerprint' => $fingerprint,
                            'entity_key' => $observation['entity'], 'severity' => $severity, 'status' => 'active',
                            'observed_value' => $observation['value'], 'threshold_value' => $threshold, 'source_state' => $sourceState,
                            'first_seen_at' => $candidateSince->format('Y-m-d H:i:s.u'), 'last_seen_at' => $nowText,
                            'created_at' => $nowText, 'updated_at' => $nowText,
                        ]);
                    } else {
                        DB::table('alert_incidents')->where('id', $active->id)->update([
                            'severity' => $severity, 'observed_value' => $observation['value'],
                            'threshold_value' => $threshold, 'source_state' => $sourceState,
                            'last_seen_at' => $nowText, 'updated_at' => $nowText,
                        ]);
                    }
                }
            } else {
                $candidateSeverity = null;
                $candidateSince = null;
                if ($active !== null) {
                    $recoveringSince ??= $now;
                    if ($recoveringSince->diffInSeconds($now) >= (int) $rule->recovery_seconds) {
                        DB::table('alert_incidents')->where('id', $active->id)->update([
                            'status' => 'recovered', 'recovered_at' => $nowText, 'updated_at' => $nowText,
                        ]);
                        $incidentId = null;
                        $recoveringSince = null;
                    }
                }
            }
            $this->saveState($stateId, $serverId, $rule->id, $observation, $candidateSeverity, $candidateSince, $incidentId, $recoveringSince, $nowText);
        }, 3);
    }

    private function severity(object $rule, array $observation, ?string $activeSeverity): ?string
    {
        if ($rule->comparator === 'event') {
            return in_array($observation['severity'] ?? null, ['warning', 'critical'], true)
                ? $observation['severity'] : null;
        }

        $value = (float) $observation['value'];
        $warning = $rule->warning_threshold === null ? null : (float) $rule->warning_threshold;
        $critical = $rule->critical_threshold === null ? null : (float) $rule->critical_threshold;
        $hysteresis = (float) $rule->hysteresis;
        if ($rule->comparator === 'not_active') {
            return $value < 1 ? 'warning' : null;
        }
        if ($rule->comparator === 'is_error') {
            return 'critical';
        }
        if ($rule->comparator === 'missing') {
            return 'critical';
        }
        if ($rule->comparator === 'gte' || $rule->comparator === 'gt') {
            if ($activeSeverity === 'critical' && $critical !== null && $value > $critical - $hysteresis) {
                return 'critical';
            }
            if ($activeSeverity === 'warning' && $warning !== null && $value > $warning - $hysteresis) {
                return 'warning';
            }
            if ($critical !== null && ($rule->comparator === 'gt' ? $value > $critical : $value >= $critical)) {
                return 'critical';
            }
            if ($warning !== null && ($rule->comparator === 'gt' ? $value > $warning : $value >= $warning)) {
                return 'warning';
            }
        }
        if ($rule->comparator === 'lte') {
            if ($activeSeverity === 'critical' && $critical !== null && $value < $critical + $hysteresis) {
                return 'critical';
            }
            if ($activeSeverity === 'warning' && $warning !== null && $value < $warning + $hysteresis) {
                return 'warning';
            }
            if ($critical !== null && $value <= $critical) {
                return 'critical';
            }
            if ($warning !== null && $value <= $warning) {
                return 'warning';
            }
        }

        return null;
    }

    private function saveState(?int $id, string $serverId, int $ruleId, array $observation, ?string $candidateSeverity, ?CarbonImmutable $candidateSince, ?int $incidentId, ?CarbonImmutable $recoveringSince, string $now): int
    {
        $data = [
            'server_id' => $serverId, 'alert_rule_id' => $ruleId, 'entity_key' => $observation['entity'],
            'candidate_severity' => $candidateSeverity, 'candidate_since' => $candidateSince?->format('Y-m-d H:i:s.u'),
            'active_incident_id' => $incidentId, 'recovering_since' => $recoveringSince?->format('Y-m-d H:i:s.u'),
            'last_value' => $observation['value'], 'last_source_state' => isset($observation['state']) ? substr((string) $observation['state'], 0, 48) : null,
            'last_evaluated_at' => $now, 'updated_at' => $now,
        ];
        if ($id === null) {
            $data['created_at'] = $now;

            return (int) DB::table('alert_rule_states')->insertGetId($data);
        }
        DB::table('alert_rule_states')->where('id', $id)->update($data);

        return $id;
    }
}
