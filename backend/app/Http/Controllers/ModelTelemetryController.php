<?php

namespace App\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ModelTelemetryController extends Controller
{
    public function index(): JsonResponse
    {
        $server = DB::table('telemetry_servers')->orderByDesc('last_seen_at')->first(['id']);
        if (! $server) {
            return response()->json(['success' => true, 'data' => [], 'availability' => 'no_samples']);
        }

        $latest = DB::table('model_runtime_samples')->select('model_id', DB::raw('MAX(sampled_at) as sampled_at'))
            ->where('server_id', $server->id)->groupBy('model_id');
        $latestLifecycleTimes = DB::table('model_lifecycle_events')
            ->select('server_id', 'model_id', DB::raw('MAX(observed_at) as observed_at'))
            ->where('server_id', $server->id)
            ->groupBy('server_id', 'model_id');
        $latestLifecycleIds = DB::table('model_lifecycle_events as candidate')
            ->joinSub($latestLifecycleTimes, 'latest_lifecycle_times', function ($join): void {
                $join->on('latest_lifecycle_times.server_id', '=', 'candidate.server_id')
                    ->on('latest_lifecycle_times.model_id', '=', 'candidate.model_id')
                    ->on('latest_lifecycle_times.observed_at', '=', 'candidate.observed_at');
            })
            ->select('candidate.server_id', 'candidate.model_id', DB::raw('MAX(candidate.id) as id'))
            ->groupBy('candidate.server_id', 'candidate.model_id');
        $rows = DB::table('model_inventory as models')
            ->leftJoinSub($latest, 'latest', function ($join): void {
                $join->on('latest.model_id', '=', 'models.model_id');
            })
            ->leftJoin('model_runtime_samples as runtime', function ($join): void {
                $join->on('runtime.model_id', '=', 'models.model_id')
                    ->on('runtime.sampled_at', '=', 'latest.sampled_at')
                    ->on('runtime.server_id', '=', 'models.server_id');
            })
            ->leftJoinSub($latestLifecycleIds, 'latest_lifecycle', function ($join): void {
                $join->on('latest_lifecycle.server_id', '=', 'models.server_id')
                    ->on('latest_lifecycle.model_id', '=', 'models.model_id');
            })
            ->leftJoin('model_lifecycle_events as lifecycle', 'lifecycle.id', '=', 'latest_lifecycle.id')
            ->where('models.server_id', $server->id)
            ->orderBy('models.display_name')
            ->limit(500)
            ->get([
                'models.model_id', 'models.display_name', 'models.status', 'models.source_state', 'models.model_path',
                'models.context_configured', 'models.max_output_configured', 'models.batch_size', 'models.ubatch_size',
                'models.context_length_catalog', 'models.native_context', 'models.parameter_count',
                'models.model_size_bytes', 'models.quantization', 'models.parallel_slots', 'models.configuration',
                'models.catalog_metadata', 'models.first_seen_at', 'models.last_seen_at',
                'runtime.sampled_at', 'runtime.active_slots', 'runtime.context_per_slot', 'runtime.prompt_tokens_total',
                'runtime.active_prompt_tokens', 'runtime.active_prompt_tokens_processed', 'runtime.active_prompt_tokens_cached',
                'runtime.active_decode_tokens', 'runtime.active_output_budget_tokens',
                'runtime.prompt_tokens_cached_total', 'runtime.decode_tokens_total', 'runtime.requests_processing',
                'runtime.requests_deferred', 'runtime.prompt_seconds_total', 'runtime.decode_seconds_total',
                'lifecycle.event_type as latest_lifecycle_event_type',
                'lifecycle.from_status as latest_lifecycle_from_status',
                'lifecycle.to_status as latest_lifecycle_to_status',
                'lifecycle.observed_at as latest_lifecycle_observed_at',
            ]);
        $rows->transform(function ($row): object {
            $row->configuration = json_decode((string) $row->configuration, true) ?: [];
            $row->catalog_metadata = json_decode((string) $row->catalog_metadata, true) ?: [];
            $row->sample_age_seconds = $row->sampled_at
                ? max(0, CarbonImmutable::parse($row->sampled_at, 'UTC')->diffInSeconds(now('UTC'), false))
                : null;

            return $row;
        });

        return response()->json(['success' => true, 'data' => $rows, 'meta' => ['count' => $rows->count(), 'server_id' => $server->id]]);
    }

    public function history(Request $request, string $modelId): JsonResponse
    {
        return (new TelemetryController)->modelRuntimeHistory($request, $modelId);
    }

    public function events(Request $request, string $modelId): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);
        $server = DB::table('telemetry_servers')->orderByDesc('last_seen_at')->first(['id']);
        $model = $server ? DB::table('model_inventory')->where('server_id', $server->id)->where('model_id', $modelId)->exists() : false;
        if (! $model) {
            return response()->json(['success' => false, 'error' => 'Модель не найдена в каталоге маршрутизатора.'], 404);
        }
        $from = isset($validated['from']) ? CarbonImmutable::parse($validated['from'])->utc() : now('UTC')->subDays(7);
        $to = isset($validated['to']) ? CarbonImmutable::parse($validated['to'])->utc() : now('UTC');
        $limit = (int) ($validated['limit'] ?? 100);
        $rows = DB::table('model_lifecycle_events')->where('server_id', $server->id)->where('model_id', $modelId)
            ->whereBetween('observed_at', [$from->format('Y-m-d H:i:s.u'), $to->format('Y-m-d H:i:s.u')])
            ->orderByDesc('observed_at')->limit($limit)->get([
                'event_type', 'from_status', 'to_status', 'observed_at', 'source',
            ]);

        return response()->json(['success' => true, 'data' => $rows, 'meta' => [
            'from_utc' => $from->toIso8601String(), 'to_utc' => $to->toIso8601String(), 'count' => $rows->count(),
        ]]);
    }
}
