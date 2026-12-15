<?php

namespace App\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LlmRequestController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'model_id' => ['nullable', 'string', 'max:191', 'regex:/^[A-Za-z0-9._:-]+$/'],
            'status' => ['nullable', 'in:in_progress,completed,error,cancelled'],
            'endpoint' => ['nullable', 'in:chat_completions,responses,completions,embeddings'],
            'client_source' => ['nullable', 'in:unknown,opencode,codex,open_webui'],
            'request_id' => ['nullable', 'uuid'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $to = isset($validated['to']) ? CarbonImmutable::parse($validated['to'])->utc() : CarbonImmutable::now('UTC');
        $from = isset($validated['from']) ? CarbonImmutable::parse($validated['from'])->utc() : $to->subDay();
        $server = DB::table('telemetry_servers')->orderByDesc('last_seen_at')->first(['id']);
        $query = DB::table('llm_requests')->where('server_id', $server?->id ?? '')
            ->whereBetween('started_at', [$from->format('Y-m-d H:i:s.u'), $to->format('Y-m-d H:i:s.u')]);
        foreach (['model_id', 'status', 'endpoint', 'client_source', 'request_id'] as $filter) {
            if (isset($validated[$filter])) {
                $query->where($filter, $validated[$filter]);
            }
        }
        $summary = (clone $query)->selectRaw(
            'COUNT(*) AS request_count, '
            .'SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS in_progress_count, '
            .'SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS error_count, '
            .'AVG(backend_first_output_ms) AS avg_first_output_ms, '
            .'AVG(gateway_first_output_ms) AS avg_gateway_first_output_ms, '
            .'COUNT(gateway_first_output_ms) AS gateway_first_output_count, '
            .'AVG(queue_wait_ms) AS avg_queue_wait_ms, '
            .'COUNT(queue_wait_ms) AS queue_timed_request_count, '
            .'AVG(duration_ms) AS avg_duration_ms, '
            .'COUNT(duration_ms) AS timed_request_count, '
            .'COUNT(token_usage_source) AS token_usage_request_count, '
            .'COUNT(prompt_tokens) AS prompt_tokens_request_count, SUM(prompt_tokens) AS prompt_tokens_total, '
            .'COUNT(completion_tokens) AS completion_tokens_request_count, SUM(completion_tokens) AS completion_tokens_total, '
            .'COUNT(reasoning_tokens) AS reasoning_tokens_request_count, SUM(reasoning_tokens) AS reasoning_tokens_total, '
            .'COUNT(cached_prompt_tokens) AS cached_prompt_tokens_request_count, SUM(cached_prompt_tokens) AS cached_prompt_tokens_total',
            ['in_progress', 'error']
        )->first();
        $periodSeconds = max(0, $from->diffInSeconds($to));
        $bucketSeconds = match (true) {
            $periodSeconds <= 3600 => 60,
            $periodSeconds <= 21600 => 300,
            $periodSeconds <= 86400 => 900,
            $periodSeconds <= 604800 => 3600,
            $periodSeconds <= 7776000 => 21600,
            default => 86400,
        };
        $driver = DB::connection()->getDriverName();
        $bucketExpression = $driver === 'sqlite'
            ? "CAST(strftime('%s', started_at) AS INTEGER) / {$bucketSeconds} * {$bucketSeconds}"
            : "FLOOR(UNIX_TIMESTAMP(started_at) / {$bucketSeconds}) * {$bucketSeconds}";
        $latencyHistory = (clone $query)->selectRaw(
            "{$bucketExpression} AS bucket_epoch, COUNT(*) AS sample_count, "
            ."SUM(CASE WHEN status = 'error' THEN 1 ELSE 0 END) AS error_count, "
            .'COUNT(backend_first_output_ms) AS first_output_count, '
            .'AVG(backend_first_output_ms) AS first_output_avg_ms, '
            .'MIN(backend_first_output_ms) AS first_output_min_ms, '
            .'MAX(backend_first_output_ms) AS first_output_max_ms, '
            .'COUNT(gateway_first_output_ms) AS gateway_first_output_count, '
            .'AVG(gateway_first_output_ms) AS gateway_first_output_avg_ms, '
            .'MIN(gateway_first_output_ms) AS gateway_first_output_min_ms, '
            .'MAX(gateway_first_output_ms) AS gateway_first_output_max_ms, '
            .'COUNT(queue_wait_ms) AS queue_wait_count, '
            .'AVG(queue_wait_ms) AS queue_wait_avg_ms, '
            .'MIN(queue_wait_ms) AS queue_wait_min_ms, '
            .'MAX(queue_wait_ms) AS queue_wait_max_ms, '
            .'COUNT(duration_ms) AS duration_count, '
            .'AVG(duration_ms) AS duration_avg_ms, '
            .'MIN(duration_ms) AS duration_min_ms, '
            .'MAX(duration_ms) AS duration_max_ms'
        )->groupBy('bucket_epoch')->orderBy('bucket_epoch')->limit(1000)->get()
            ->map(static fn (object $row): array => [
                'bucket_at' => CarbonImmutable::createFromTimestampUTC((int) $row->bucket_epoch)->toIso8601String(),
                'sample_count' => (int) $row->sample_count,
                'error_count' => (int) $row->error_count,
                'first_output_count' => (int) $row->first_output_count,
                'first_output_avg_ms' => $row->first_output_avg_ms === null ? null : (int) round((float) $row->first_output_avg_ms),
                'first_output_min_ms' => $row->first_output_min_ms === null ? null : (int) $row->first_output_min_ms,
                'first_output_max_ms' => $row->first_output_max_ms === null ? null : (int) $row->first_output_max_ms,
                'gateway_first_output_count' => (int) $row->gateway_first_output_count,
                'gateway_first_output_avg_ms' => $row->gateway_first_output_avg_ms === null ? null : (int) round((float) $row->gateway_first_output_avg_ms),
                'gateway_first_output_min_ms' => $row->gateway_first_output_min_ms === null ? null : (int) $row->gateway_first_output_min_ms,
                'gateway_first_output_max_ms' => $row->gateway_first_output_max_ms === null ? null : (int) $row->gateway_first_output_max_ms,
                'queue_wait_count' => (int) $row->queue_wait_count,
                'queue_wait_avg_ms' => $row->queue_wait_avg_ms === null ? null : (int) round((float) $row->queue_wait_avg_ms),
                'queue_wait_min_ms' => $row->queue_wait_min_ms === null ? null : (int) $row->queue_wait_min_ms,
                'queue_wait_max_ms' => $row->queue_wait_max_ms === null ? null : (int) $row->queue_wait_max_ms,
                'duration_count' => (int) $row->duration_count,
                'duration_avg_ms' => $row->duration_avg_ms === null ? null : (int) round((float) $row->duration_avg_ms),
                'duration_min_ms' => $row->duration_min_ms === null ? null : (int) $row->duration_min_ms,
                'duration_max_ms' => $row->duration_max_ms === null ? null : (int) $row->duration_max_ms,
            ])->all();
        $tokenUsageHistory = (clone $query)->selectRaw(
            "{$bucketExpression} AS bucket_epoch, COUNT(*) AS sample_count, "
            .'COUNT(prompt_tokens) AS prompt_token_request_count, SUM(prompt_tokens) AS prompt_tokens, '
            .'COUNT(completion_tokens) AS completion_token_request_count, SUM(completion_tokens) AS completion_tokens, '
            .'COUNT(cached_prompt_tokens) AS cached_prompt_token_request_count, SUM(cached_prompt_tokens) AS cached_prompt_tokens'
        )->groupBy('bucket_epoch')->orderBy('bucket_epoch')->limit(1000)->get()
            ->map(static fn (object $row): array => [
                'bucket_at' => CarbonImmutable::createFromTimestampUTC((int) $row->bucket_epoch)->toIso8601String(),
                'sample_count' => (int) $row->sample_count,
                'prompt_token_request_count' => (int) $row->prompt_token_request_count,
                'prompt_tokens' => $row->prompt_tokens === null ? null : (int) $row->prompt_tokens,
                'completion_token_request_count' => (int) $row->completion_token_request_count,
                'completion_tokens' => $row->completion_tokens === null ? null : (int) $row->completion_tokens,
                'cached_prompt_token_request_count' => (int) $row->cached_prompt_token_request_count,
                'cached_prompt_tokens' => $row->cached_prompt_tokens === null ? null : (int) $row->cached_prompt_tokens,
            ])->all();
        $statusCounts = (clone $query)->select('status')->selectRaw('COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $clientSources = (clone $query)->select('client_source', 'client_source_basis')
            ->selectRaw('COUNT(*) AS request_count, SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS error_count', ['error'])
            ->selectRaw('AVG(duration_ms) AS avg_duration_ms, COUNT(duration_ms) AS timed_request_count')
            ->selectRaw('COUNT(token_usage_source) AS token_usage_request_count, COUNT(prompt_tokens) AS prompt_tokens_request_count, SUM(prompt_tokens) AS prompt_tokens_total')
            ->selectRaw('COUNT(completion_tokens) AS completion_tokens_request_count, SUM(completion_tokens) AS completion_tokens_total')
            ->groupBy('client_source', 'client_source_basis')->orderBy('client_source')->get()
            ->map(static fn (object $row): array => [
                'source' => $row->client_source,
                'basis' => $row->client_source_basis,
                'request_count' => (int) $row->request_count,
                'error_count' => (int) $row->error_count,
                'avg_duration_ms' => $row->avg_duration_ms === null ? null : (int) round((float) $row->avg_duration_ms),
                'timed_request_count' => (int) $row->timed_request_count,
                'token_usage_request_count' => (int) $row->token_usage_request_count,
                'prompt_tokens_request_count' => (int) $row->prompt_tokens_request_count,
                'prompt_tokens_total' => $row->prompt_tokens_total === null ? null : (int) $row->prompt_tokens_total,
                'completion_tokens_request_count' => (int) $row->completion_tokens_request_count,
                'completion_tokens_total' => $row->completion_tokens_total === null ? null : (int) $row->completion_tokens_total,
            ])->all();
        $page = $query->orderByDesc('started_at')->orderByDesc('id')->paginate((int) ($validated['per_page'] ?? 50));
        $items = $page->getCollection()->map(static fn (object $row): array => [
            'request_id' => $row->request_id,
            'model_id' => $row->model_id,
            'llama_slot_id' => $row->llama_slot_id === null ? null : (int) $row->llama_slot_id,
            'slot_assignment_basis' => $row->slot_assignment_basis,
            'endpoint' => $row->endpoint,
            'client_source' => $row->client_source,
            'client_source_basis' => $row->client_source_basis,
            'status' => $row->status,
            'started_at' => CarbonImmutable::parse($row->started_at, 'UTC')->toIso8601String(),
            'finished_at' => $row->finished_at === null ? null : CarbonImmutable::parse($row->finished_at, 'UTC')->toIso8601String(),
            'http_status' => $row->http_status === null ? null : (int) $row->http_status,
            'backend_first_output_ms' => $row->backend_first_output_ms === null ? null : (int) $row->backend_first_output_ms,
            'gateway_first_output_ms' => $row->gateway_first_output_ms === null ? null : (int) $row->gateway_first_output_ms,
            'queue_wait_ms' => $row->queue_wait_ms === null ? null : (int) $row->queue_wait_ms,
            'duration_ms' => $row->duration_ms === null ? null : (int) $row->duration_ms,
            'prompt_tokens' => $row->prompt_tokens === null ? null : (int) $row->prompt_tokens,
            'completion_tokens' => $row->completion_tokens === null ? null : (int) $row->completion_tokens,
            'reasoning_tokens' => $row->reasoning_tokens === null ? null : (int) $row->reasoning_tokens,
            'cached_prompt_tokens' => $row->cached_prompt_tokens === null ? null : (int) $row->cached_prompt_tokens,
            'decode_window_ms' => $row->decode_window_ms === null ? null : (int) $row->decode_window_ms,
            'token_usage_source' => $row->token_usage_source,
            'error_code' => $row->error_code,
        ])->all();

        return response()->json([
            'success' => true,
            'data' => $items,
            'meta' => [
                'from_utc' => $from->toIso8601String(),
                'to_utc' => $to->toIso8601String(),
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'summary' => [
                    'request_count' => (int) ($summary->request_count ?? 0),
                    'in_progress_count' => (int) ($summary->in_progress_count ?? 0),
                    'error_count' => (int) ($summary->error_count ?? 0),
                    'avg_first_output_ms' => $summary->avg_first_output_ms === null ? null : (int) round((float) $summary->avg_first_output_ms),
                    'avg_gateway_first_output_ms' => $summary->avg_gateway_first_output_ms === null ? null : (int) round((float) $summary->avg_gateway_first_output_ms),
                    'gateway_first_output_count' => (int) ($summary->gateway_first_output_count ?? 0),
                    'avg_queue_wait_ms' => $summary->avg_queue_wait_ms === null ? null : (int) round((float) $summary->avg_queue_wait_ms),
                    'queue_timed_request_count' => (int) ($summary->queue_timed_request_count ?? 0),
                    'avg_duration_ms' => $summary->avg_duration_ms === null ? null : (int) round((float) $summary->avg_duration_ms),
                    'timed_request_count' => (int) ($summary->timed_request_count ?? 0),
                    'token_usage' => [
                        'measured_request_count' => (int) ($summary->token_usage_request_count ?? 0),
                        'prompt_tokens_request_count' => (int) ($summary->prompt_tokens_request_count ?? 0),
                        'prompt_tokens_total' => $summary->prompt_tokens_total === null ? null : (int) $summary->prompt_tokens_total,
                        'completion_tokens_request_count' => (int) ($summary->completion_tokens_request_count ?? 0),
                        'completion_tokens_total' => $summary->completion_tokens_total === null ? null : (int) $summary->completion_tokens_total,
                        'reasoning_tokens_request_count' => (int) ($summary->reasoning_tokens_request_count ?? 0),
                        'reasoning_tokens_total' => $summary->reasoning_tokens_total === null ? null : (int) $summary->reasoning_tokens_total,
                        'cached_prompt_tokens_request_count' => (int) ($summary->cached_prompt_tokens_request_count ?? 0),
                        'cached_prompt_tokens_total' => $summary->cached_prompt_tokens_total === null ? null : (int) $summary->cached_prompt_tokens_total,
                        'source' => 'upstream_sse',
                    ],
                    'status_counts' => (object) $statusCounts->map(static fn ($count): int => (int) $count)->all(),
                    'timing_scope' => 'queue_wait_ms measures wait from full body receipt through GPU lease acquisition. started_at, backend_first_output_ms and duration_ms begin after lease/model preparation immediately before upstream forwarding; queue_wait_ms is not added to started_at. gateway_first_output_ms measures from full body receipt to first generated SSE delta, including lease wait and model preparation, excluding client upload/network delivery.',
                ],
                'latency_resolution_seconds' => $bucketSeconds,
                'latency_history' => $latencyHistory,
                'token_usage_history' => $tokenUsageHistory,
                'client_sources' => $clientSources,
                'client_attribution' => 'Known client categories are self-reported by User-Agent and may be spoofed; unknown remains explicit. Client IP and user identity are not collected.',
                'payloads_stored' => false,
                'timing_scope' => 'queue_wait_ms measures wait from full body receipt through GPU lease acquisition. started_at, backend_first_output_ms and duration_ms begin after lease/model preparation immediately before upstream forwarding; queue_wait_ms is not added to started_at. gateway_first_output_ms measures from full body receipt to first generated SSE delta, including lease wait and model preparation, excluding client upload/network delivery.',
            ],
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'model_id' => ['nullable', 'string', 'max:191', 'regex:/^[A-Za-z0-9._:-]+$/'],
            'status' => ['nullable', 'in:in_progress,completed,error,cancelled'],
            'endpoint' => ['nullable', 'in:chat_completions,responses,completions,embeddings'],
            'client_source' => ['nullable', 'in:unknown,opencode,codex,open_webui'],
            'request_id' => ['nullable', 'uuid'],
            'format' => ['required', 'in:csv,json'],
        ]);
        $to = isset($validated['to']) ? CarbonImmutable::parse($validated['to'])->utc() : CarbonImmutable::now('UTC');
        $from = isset($validated['from']) ? CarbonImmutable::parse($validated['from'])->utc() : $to->subDay();
        $server = DB::table('telemetry_servers')->orderByDesc('last_seen_at')->value('id');
        $query = DB::table('llm_requests')->where('server_id', $server ?? '')
            ->whereBetween('started_at', [$from->format('Y-m-d H:i:s.u'), $to->format('Y-m-d H:i:s.u')]);
        foreach (['model_id', 'status', 'endpoint', 'client_source', 'request_id'] as $filter) {
            if (isset($validated[$filter])) {
                $query->where($filter, $validated[$filter]);
            }
        }
        $query->select([
            'id',
            'request_id', 'model_id', 'llama_slot_id', 'slot_assignment_basis', 'endpoint', 'client_source', 'client_source_basis', 'status', 'started_at', 'finished_at',
            'http_status', 'backend_first_output_ms', 'gateway_first_output_ms', 'queue_wait_ms', 'duration_ms', 'error_code',
            'prompt_tokens', 'completion_tokens', 'reasoning_tokens', 'cached_prompt_tokens', 'decode_window_ms', 'token_usage_source',
        ])->orderBy('id');

        $format = $validated['format'];
        $filename = 'llm-requests-'.$from->format('Ymd-His').'-'.$to->format('Ymd-His').'.'.$format;

        return response()->streamDownload(function () use ($query, $format): void {
            $output = fopen('php://output', 'wb');
            if ($output === false) {
                return;
            }
            if ($format === 'csv') {
                fwrite($output, "\xEF\xBB\xBF");
                fputcsv($output, [
                    'request_id', 'model_id', 'llama_slot_id', 'slot_assignment_basis', 'endpoint', 'client_source', 'client_source_basis', 'status', 'started_at', 'finished_at',
                    'http_status', 'backend_first_output_ms', 'gateway_first_output_ms', 'queue_wait_ms', 'duration_ms', 'error_code',
                    'prompt_tokens', 'completion_tokens', 'reasoning_tokens', 'cached_prompt_tokens', 'decode_window_ms', 'token_usage_source',
                ], ';', '"', '\\');
                $query->chunkById(500, function ($rows) use ($output): void {
                    foreach ($rows as $row) {
                        $values = $this->exportValues($row);
                        fputcsv($output, array_map($this->safeCsvCell(...), $values), ';', '"', '\\');
                    }
                });
            } else {
                fwrite($output, '[');
                $first = true;
                $query->chunkById(500, function ($rows) use ($output, &$first): void {
                    foreach ($rows as $row) {
                        if (! $first) {
                            fwrite($output, ',');
                        }
                        fwrite($output, json_encode($this->exportValues($row), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
                        $first = false;
                    }
                });
                fwrite($output, ']');
            }
            fclose($output);
        }, $filename, [
            'Content-Type' => $format === 'csv' ? 'text/csv; charset=UTF-8' : 'application/json; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return array<string, int|string|null> */
    private function exportValues(object $row): array
    {
        return [
            'request_id' => $row->request_id,
            'model_id' => $row->model_id,
            'llama_slot_id' => $row->llama_slot_id === null ? null : (int) $row->llama_slot_id,
            'slot_assignment_basis' => $row->slot_assignment_basis,
            'endpoint' => $row->endpoint,
            'client_source' => $row->client_source,
            'client_source_basis' => $row->client_source_basis,
            'status' => $row->status,
            'started_at' => CarbonImmutable::parse($row->started_at, 'UTC')->toIso8601String(),
            'finished_at' => $row->finished_at === null ? null : CarbonImmutable::parse($row->finished_at, 'UTC')->toIso8601String(),
            'http_status' => $row->http_status === null ? null : (int) $row->http_status,
            'backend_first_output_ms' => $row->backend_first_output_ms === null ? null : (int) $row->backend_first_output_ms,
            'gateway_first_output_ms' => $row->gateway_first_output_ms === null ? null : (int) $row->gateway_first_output_ms,
            'queue_wait_ms' => $row->queue_wait_ms === null ? null : (int) $row->queue_wait_ms,
            'duration_ms' => $row->duration_ms === null ? null : (int) $row->duration_ms,
            'prompt_tokens' => $row->prompt_tokens === null ? null : (int) $row->prompt_tokens,
            'completion_tokens' => $row->completion_tokens === null ? null : (int) $row->completion_tokens,
            'reasoning_tokens' => $row->reasoning_tokens === null ? null : (int) $row->reasoning_tokens,
            'cached_prompt_tokens' => $row->cached_prompt_tokens === null ? null : (int) $row->cached_prompt_tokens,
            'decode_window_ms' => $row->decode_window_ms === null ? null : (int) $row->decode_window_ms,
            'token_usage_source' => $row->token_usage_source,
            'error_code' => $row->error_code,
        ];
    }

    private function safeCsvCell(int|string|null $value): int|string|null
    {
        if (is_string($value) && preg_match('/\A[\x00-\x20]*[=+@-]/u', $value) === 1) {
            return "'".$value;
        }

        return $value;
    }
}
