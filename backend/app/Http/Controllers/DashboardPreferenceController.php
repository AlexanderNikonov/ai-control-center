<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DashboardPreferenceController extends Controller
{
    private const WIDGETS = ['summary', 'ai-platform', 'events', 'gpus', 'system', 'history'];

    private const DEFAULTS = [
        'order' => self::WIDGETS,
        'visible' => self::WIDGETS,
        'layout' => 'balanced',
    ];

    public function index(Request $request): JsonResponse
    {
        $json = DB::table('user_preferences')
            ->where('user_id', $request->user()->id)
            ->where('key', 'dashboard_layout')
            ->value('value');
        $stored = is_string($json) ? json_decode($json, true) : null;
        $preferences = is_array($stored) ? array_replace(self::DEFAULTS, array_intersect_key($stored, self::DEFAULTS)) : self::DEFAULTS;

        if (! $this->validStoredPreferences($preferences)) {
            $preferences = self::DEFAULTS;
        }

        return response()->json(['success' => true, 'data' => $preferences]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'order' => ['required', 'array', 'size:6'],
            'order.*' => ['required', 'string', 'distinct', Rule::in(self::WIDGETS)],
            'visible' => ['required', 'array', 'min:1', 'max:6'],
            'visible.*' => ['required', 'string', 'distinct', Rule::in(self::WIDGETS)],
            'layout' => ['required', Rule::in(['balanced', 'wide'])],
        ]);

        $value = [
            'order' => array_values($validated['order']),
            'visible' => array_values($validated['visible']),
            'layout' => $validated['layout'],
        ];
        $now = now();
        DB::table('user_preferences')->upsert([[
            'user_id' => $request->user()->id,
            'key' => 'dashboard_layout',
            'value' => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['user_id', 'key'], ['value', 'updated_at']);

        return response()->json(['success' => true, 'data' => $value]);
    }

    private function validStoredPreferences(array $preferences): bool
    {
        $order = $preferences['order'] ?? null;
        $visible = $preferences['visible'] ?? null;

        return is_array($order) && count($order) === count(self::WIDGETS)
            && count(array_unique($order)) === count(self::WIDGETS) && array_diff($order, self::WIDGETS) === []
            && is_array($visible) && $visible !== [] && count($visible) <= count(self::WIDGETS)
            && count(array_unique($visible)) === count($visible) && array_diff($visible, self::WIDGETS) === []
            && in_array($preferences['layout'] ?? null, ['balanced', 'wide'], true);
    }
}
