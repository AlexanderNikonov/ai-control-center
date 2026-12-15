<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class RefreshIntervalPreferenceController extends Controller
{
    private const ALLOWED_INTERVALS = [5, 10, 15, 30];

    public function show(Request $request): JsonResponse
    {
        $stored = DB::table('user_preferences')
            ->where('user_id', $request->user()->id)
            ->where('key', 'panel_refresh_seconds')
            ->value('value');
        $seconds = is_string($stored) ? json_decode($stored, true) : null;

        if (! is_int($seconds) || ! in_array($seconds, self::ALLOWED_INTERVALS, true)) {
            $legacy = DB::table('settings')->where('key', 'panel.refresh_seconds')->value('value');
            $legacyValue = is_string($legacy) ? json_decode($legacy, true) : null;
            $seconds = is_int($legacyValue) && in_array($legacyValue, self::ALLOWED_INTERVALS, true) ? $legacyValue : 10;
        }

        return response()->json(['success' => true, 'data' => ['refresh_seconds' => $seconds]]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'refresh_seconds' => ['required', 'integer', Rule::in(self::ALLOWED_INTERVALS)],
        ]);
        $now = now();
        DB::table('user_preferences')->upsert([[
            'user_id' => $request->user()->id,
            'key' => 'panel_refresh_seconds',
            'value' => json_encode((int) $validated['refresh_seconds'], JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['user_id', 'key'], ['value', 'updated_at']);

        return response()->json(['success' => true, 'data' => ['refresh_seconds' => (int) $validated['refresh_seconds']]]);
    }
}
