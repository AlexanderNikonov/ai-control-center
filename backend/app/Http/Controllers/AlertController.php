<?php

namespace App\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AlertController extends Controller
{
    public function index(): JsonResponse
    {
        $server = DB::table('telemetry_servers')->orderByDesc('last_seen_at')->first(['id', 'hostname']);
        $serverId = $server?->id ?? '';
        $rules = DB::table('alert_rules')->orderBy('supported', 'desc')->orderBy('name')->get()->map(static function (object $rule): array {
            return [
                'id' => (int) $rule->id, 'key' => $rule->rule_key, 'name' => $rule->name,
                'description' => $rule->description, 'metric_key' => $rule->metric_key,
                'comparator' => $rule->comparator, 'warning_threshold' => $rule->warning_threshold === null ? null : (float) $rule->warning_threshold,
                'critical_threshold' => $rule->critical_threshold === null ? null : (float) $rule->critical_threshold,
                'hysteresis' => (float) $rule->hysteresis, 'hold_seconds' => (int) $rule->hold_seconds,
                'recovery_seconds' => (int) $rule->recovery_seconds, 'enabled' => (bool) $rule->enabled,
                'supported' => (bool) $rule->supported, 'unsupported_reason' => $rule->unsupported_reason,
            ];
        })->all();
        $incidents = DB::table('alert_incidents as incident')->join('alert_rules as rule', 'rule.id', '=', 'incident.alert_rule_id')
            ->leftJoin('users as user', 'user.id', '=', 'incident.acknowledged_by')
            ->where('incident.server_id', $serverId)->orderByRaw("CASE WHEN incident.status = 'active' THEN 0 ELSE 1 END")
            ->orderByDesc('incident.last_seen_at')->limit(200)
            ->get([
                'incident.id', 'incident.fingerprint', 'incident.entity_key', 'incident.severity', 'incident.status',
                'incident.observed_value', 'incident.threshold_value', 'incident.source_state', 'incident.first_seen_at',
                'incident.last_seen_at', 'incident.recovered_at', 'incident.acknowledged_at',
                'incident.acknowledgement_comment', 'rule.rule_key', 'rule.name as rule_name', 'rule.metric_key',
                'user.name as acknowledged_by_name',
            ])->map(static function (object $incident): array {
                return [
                    'id' => (int) $incident->id, 'fingerprint' => $incident->fingerprint,
                    'entity_key' => $incident->entity_key, 'severity' => $incident->severity,
                    'status' => $incident->status,
                    'observed_value' => $incident->observed_value === null ? null : (float) $incident->observed_value,
                    'threshold_value' => $incident->threshold_value === null ? null : (float) $incident->threshold_value,
                    'source_state' => $incident->source_state, 'first_seen_at' => self::iso($incident->first_seen_at),
                    'last_seen_at' => self::iso($incident->last_seen_at), 'recovered_at' => self::iso($incident->recovered_at),
                    'acknowledged_at' => self::iso($incident->acknowledged_at),
                    'acknowledgement_comment' => $incident->acknowledgement_comment,
                    'acknowledged_by_name' => $incident->acknowledged_by_name,
                    'rule_key' => $incident->rule_key, 'rule_name' => $incident->rule_name,
                    'metric_key' => $incident->metric_key,
                ];
            })->all();

        $health = $serverId === '' ? null : DB::table('telemetry_collector_health')->where('server_id', $serverId)->first(['last_success_at', 'status']);
        $activeCount = DB::table('alert_incidents')->where('server_id', $serverId)->where('status', 'active')->count();

        return response()->json([
            'success' => true,
            'data' => ['server' => $server, 'rules' => $rules, 'incidents' => $incidents],
            'meta' => [
                'active_count' => $activeCount,
                'collector_status' => $health?->status,
                'last_success_at' => self::iso($health?->last_success_at),
                'generated_at' => CarbonImmutable::now('UTC')->toIso8601String(),
                'mode' => 'monitoring_only',
                'mutations_automatic' => false,
            ],
        ]);
    }

    public function updateRule(Request $request, string $ruleKey): JsonResponse
    {
        if ($response = $this->requireAdmin($request)) {
            return $response;
        }
        $rule = DB::table('alert_rules')->where('rule_key', $ruleKey)->first();
        abort_if($rule === null, 404);
        abort_if(! $rule->supported, 422, 'Источник метрики пока не поддерживается.');

        $data = $request->validate([
            'warning_threshold' => ['sometimes', 'nullable', 'numeric', 'between:0,1000000000000000'],
            'critical_threshold' => ['sometimes', 'nullable', 'numeric', 'between:0,1000000000000000'],
            'hysteresis' => ['sometimes', 'numeric', 'between:0,1000000000000000'],
            'hold_seconds' => ['sometimes', 'integer', 'between:15,3600'],
            'recovery_seconds' => ['sometimes', 'integer', 'between:15,3600'],
            'enabled' => ['sometimes', 'boolean'],
        ]);
        $warning = array_key_exists('warning_threshold', $data) ? $data['warning_threshold'] : $rule->warning_threshold;
        $critical = array_key_exists('critical_threshold', $data) ? $data['critical_threshold'] : $rule->critical_threshold;
        if (($rule->comparator === 'gte' || $rule->comparator === 'gt') && $warning !== null && $critical !== null && (float) $critical < (float) $warning) {
            throw ValidationException::withMessages(['critical_threshold' => 'Критический порог должен быть не ниже порога предупреждения.']);
        }
        if ($rule->comparator === 'lte' && $warning !== null && $critical !== null && (float) $critical > (float) $warning) {
            throw ValidationException::withMessages(['critical_threshold' => 'Критический порог должен быть не выше порога предупреждения.']);
        }
        if ($ruleKey === 'gpu_vram_free' && $critical !== null && (float) $critical < 134_217_728) {
            throw ValidationException::withMessages(['critical_threshold' => 'Критический порог сохраняет резерв VRAM не менее 128 MiB.']);
        }
        if ($ruleKey === 'gpu_temperature' && $critical !== null && (float) $critical > 80) {
            throw ValidationException::withMessages(['critical_threshold' => 'Критический порог GPU не может превышать 80 °C.']);
        }
        if ($ruleKey === 'ai_disk_free' && $critical !== null && (float) $critical < 32_212_254_720) {
            throw ValidationException::withMessages(['critical_threshold' => 'Критический порог не может быть ниже обязательного резерва диска 30 GiB.']);
        }
        if ($ruleKey === 'ai_disk_free' && array_key_exists('enabled', $data) && ! $data['enabled']) {
            throw ValidationException::withMessages(['enabled' => 'Контроль обязательного резерва диска нельзя отключить.']);
        }

        DB::table('alert_rules')->where('id', $rule->id)->update([...$data, 'updated_at' => now('UTC')]);

        return response()->json(['success' => true, 'message' => 'Правило оповещения сохранено.']);
    }

    public function acknowledge(Request $request, int $incidentId): JsonResponse
    {
        if ($response = $this->requireAdmin($request)) {
            return $response;
        }
        $data = $request->validate(['comment' => ['nullable', 'string', 'max:500']]);
        $updated = DB::table('alert_incidents')->where('id', $incidentId)->update([
            'acknowledged_at' => now('UTC'), 'acknowledged_by' => $request->user()->id,
            'acknowledgement_comment' => isset($data['comment']) ? trim($data['comment']) : null,
            'updated_at' => now('UTC'),
        ]);
        abort_if($updated === 0 && ! DB::table('alert_incidents')->where('id', $incidentId)->exists(), 404);

        return response()->json(['success' => true, 'message' => 'Просмотр инцидента отмечен. Инцидент останется активным до восстановления метрики.']);
    }

    private function requireAdmin(Request $request): ?JsonResponse
    {
        return $request->user()?->role === 'admin'
            ? null
            : response()->json(['success' => false, 'error' => 'Требуются права администратора.'], 403);
    }

    private static function iso(?string $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value, 'UTC')->toIso8601String();
    }
}
