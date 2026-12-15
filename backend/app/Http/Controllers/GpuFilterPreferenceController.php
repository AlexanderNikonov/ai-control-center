<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class GpuFilterPreferenceController extends Controller
{
    private const KEY = 'ui_gpu_filters';

    private const PERIODS = ['live', '5m', '15m', '30m', '1h', '3h', '6h', '12h', '24h', 'today', 'yesterday', '7d', '30d', '90d', 'month', 'previous-month', '1y', 'all', 'custom'];

    private const DEFAULTS = [
        'search' => '', 'activity' => 'all', 'sort' => 'index', 'view' => 'cards',
        'selected_uuids' => [], 'compare_open' => false, 'heatmap_metric' => 'utilization', 'heatmap_period' => '1h',
    ];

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
        // Full snapshots are sent by the current UI, but an older browser tab
        // can submit only changed fields. Merge partial input into the
        // account's stored snapshot before applying the same strict rules.
        $storedJson = DB::table('user_preferences')
            ->where('user_id', $request->user()->id)
            ->where('key', self::KEY)
            ->value('value');
        $stored = is_string($storedJson) ? json_decode($storedJson, true) : null;
        // Some older browser bundles serialized unset controls as explicit
        // nulls. Treat those the same as omitted fields so valid saved/default
        // values survive; non-null invalid values still fail validation.
        $incoming = array_filter($request->json()->all(), static fn (mixed $value): bool => $value !== null);
        $candidate = array_replace($this->normalize($stored), $incoming);

        $validated = validator($candidate, [
            // Empty search and no selected GPUs are valid UI states.
            'search' => ['present', 'string', 'max:100', 'regex:/\A[^\x00-\x1F\x7F]*\z/u'],
            'activity' => ['required', 'string', Rule::in(['all', 'active', 'idle'])],
            'sort' => ['required', 'string', Rule::in(['index', 'utilization', 'temperature', 'memory', 'power'])],
            'view' => ['required', 'string', Rule::in(['cards', 'table'])],
            'selected_uuids' => ['present', 'array', 'max:4'],
            'selected_uuids.*' => ['required', 'string', 'distinct', 'max:100', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'compare_open' => ['required', 'boolean'],
            'heatmap_metric' => ['required', 'string', Rule::in(['utilization', 'temperature', 'memory'])],
            'heatmap_period' => ['required', 'string', Rule::in(self::PERIODS)],
        ])->validate();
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
        $selected = $value['selected_uuids'] ?? [];
        $selected = is_array($selected) ? array_values(array_filter($selected, static fn (mixed $uuid): bool => is_string($uuid) && strlen($uuid) <= 100 && preg_match('/\A[A-Za-z0-9._:-]+\z/', $uuid) === 1)) : [];
        $selected = array_slice(array_values(array_unique($selected)), 0, 4);
        $search = $value['search'] ?? self::DEFAULTS['search'];

        return [
            'search' => is_string($search) && strlen($search) <= 100 && preg_match('/\A[^\x00-\x1F\x7F]*\z/u', $search) === 1 ? trim($search) : self::DEFAULTS['search'],
            'activity' => in_array($value['activity'] ?? null, ['all', 'active', 'idle'], true) ? $value['activity'] : self::DEFAULTS['activity'],
            'sort' => in_array($value['sort'] ?? null, ['index', 'utilization', 'temperature', 'memory', 'power'], true) ? $value['sort'] : self::DEFAULTS['sort'],
            'view' => in_array($value['view'] ?? null, ['cards', 'table'], true) ? $value['view'] : self::DEFAULTS['view'],
            'selected_uuids' => $selected,
            'compare_open' => filter_var($value['compare_open'] ?? self::DEFAULTS['compare_open'], FILTER_VALIDATE_BOOL) && count($selected) >= 2,
            'heatmap_metric' => in_array($value['heatmap_metric'] ?? null, ['utilization', 'temperature', 'memory'], true) ? $value['heatmap_metric'] : self::DEFAULTS['heatmap_metric'],
            'heatmap_period' => in_array($value['heatmap_period'] ?? null, self::PERIODS, true) ? $value['heatmap_period'] : self::DEFAULTS['heatmap_period'],
        ];
    }
}
