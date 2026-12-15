<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CollectorSettingsController extends Controller
{
    private const SETTING_KEY = 'telemetry.collection_interval_seconds';

    public function show(Request $request): JsonResponse
    {
        if ($request->user()?->role !== 'admin') {
            return response()->json(['success' => false, 'error' => 'Требуются права администратора.'], 403);
        }

        return response()->json(['success' => true, 'data' => [
            'system_gpu_interval_seconds' => $this->effectiveInterval(),
            'minimum_seconds' => 5,
            'maximum_seconds' => 30,
        ]]);
    }

    public function update(Request $request): JsonResponse
    {
        if ($request->user()?->role !== 'admin') {
            return response()->json(['success' => false, 'error' => 'Требуются права администратора.'], 403);
        }

        $validated = $request->validate([
            'system_gpu_interval_seconds' => ['required', 'integer', 'between:5,30'],
        ]);
        $now = now();
        DB::table('settings')->upsert([[
            'key' => self::SETTING_KEY,
            'value' => json_encode((int) $validated['system_gpu_interval_seconds'], JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['key'], ['value', 'updated_at']);

        return $this->show($request);
    }

    private function effectiveInterval(): int
    {
        $fallback = max(5, min(30, (int) env('TELEMETRY_INTERVAL_SECONDS', 5)));
        $stored = DB::table('settings')->where('key', self::SETTING_KEY)->value('value');
        $seconds = is_string($stored) ? json_decode($stored, true) : null;

        return is_int($seconds) && $seconds >= 5 && $seconds <= 30 ? $seconds : $fallback;
    }
}
