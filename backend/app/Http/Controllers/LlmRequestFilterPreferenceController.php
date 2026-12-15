<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class LlmRequestFilterPreferenceController extends Controller
{
    private const KEY = 'ui_llm_request_filters';

    private const STATUSES = ['in_progress', 'completed', 'error', 'cancelled'];

    private const ENDPOINTS = ['chat_completions', 'responses', 'completions', 'embeddings'];

    private const CLIENT_SOURCES = ['opencode', 'codex', 'open_webui', 'unknown'];

    public function show(Request $request): JsonResponse
    {
        $json = DB::table('user_preferences')
            ->where('user_id', $request->user()->id)
            ->where('key', self::KEY)
            ->value('value');
        $stored = is_string($json) ? json_decode($json, true) : null;

        return response()->json(['success' => true, 'data' => $this->normalize($stored)]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'model_id' => ['nullable', 'string', 'max:191', 'regex:/\A[A-Za-z0-9._:_-]*\z/'],
            'status' => ['nullable', 'string', Rule::in(self::STATUSES)],
            'endpoint' => ['nullable', 'string', Rule::in(self::ENDPOINTS)],
            'client_source' => ['nullable', 'string', Rule::in(self::CLIENT_SOURCES)],
            'request_id' => ['nullable', 'string', 'max:64', 'regex:/\A[A-Za-z0-9._:_-]*\z/'],
        ]);
        $filters = $this->normalize($validated);
        $now = now();
        DB::table('user_preferences')->upsert([[
            'user_id' => $request->user()->id,
            'key' => self::KEY,
            'value' => json_encode($filters, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['user_id', 'key'], ['value', 'updated_at']);

        return response()->json(['success' => true, 'data' => $filters]);
    }

    private function normalize(mixed $value): array
    {
        $value = is_array($value) ? $value : [];
        $modelId = $value['model_id'] ?? '';
        $requestId = $value['request_id'] ?? '';

        return [
            'model_id' => is_string($modelId) && strlen($modelId) <= 191 && preg_match('/\A[A-Za-z0-9._:_-]*\z/', $modelId) ? $modelId : '',
            'status' => in_array($value['status'] ?? null, self::STATUSES, true) ? $value['status'] : '',
            'endpoint' => in_array($value['endpoint'] ?? null, self::ENDPOINTS, true) ? $value['endpoint'] : '',
            'client_source' => in_array($value['client_source'] ?? null, self::CLIENT_SOURCES, true) ? $value['client_source'] : '',
            'request_id' => is_string($requestId) && strlen($requestId) <= 64 && preg_match('/\A[A-Za-z0-9._:_-]*\z/', $requestId) ? $requestId : '',
        ];
    }
}
