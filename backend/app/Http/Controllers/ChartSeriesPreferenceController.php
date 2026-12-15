<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ChartSeriesPreferenceController extends Controller
{
    private const PREFIX = 'chart_series:';

    public function index(Request $request): JsonResponse
    {
        $rows = DB::table('user_preferences')
            ->where('user_id', $request->user()->id)
            ->where('key', 'like', self::PREFIX.'%')
            ->get(['value']);
        $preferences = [];

        foreach ($rows as $row) {
            $stored = is_string($row->value) ? json_decode($row->value, true) : null;
            if (! is_array($stored)) {
                continue;
            }
            $key = $stored['key'] ?? null;
            $hidden = $stored['hidden'] ?? null;
            if (! $this->validStoredPreference($key, $hidden)) {
                continue;
            }
            $preferences[$key] = array_values($hidden);
        }

        return response()->json(['success' => true, 'data' => $preferences]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'key' => ['required', 'string', 'min:1', 'max:160'],
            'hidden' => ['present', 'array', 'max:80'],
            'hidden.*' => ['required', 'string', 'max:160', 'distinct'],
        ]);
        $key = trim($validated['key']);
        if ($key === '') {
            return response()->json(['message' => 'The key field is required.'], 422);
        }
        $hidden = array_values($validated['hidden']);
        $now = now();
        $storageKey = self::PREFIX.hash('sha256', $key);
        $value = json_encode(['key' => $key, 'hidden' => $hidden], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        DB::table('user_preferences')->upsert([[
            'user_id' => $request->user()->id,
            'key' => $storageKey,
            'value' => $value,
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['user_id', 'key'], ['value', 'updated_at']);

        return response()->json(['success' => true, 'data' => ['key' => $key, 'hidden' => $hidden]]);
    }

    private function validStoredPreference(mixed $key, mixed $hidden): bool
    {
        if (! is_string($key) || trim($key) === '' || strlen($key) > 160 || ! is_array($hidden) || count($hidden) > 80) {
            return false;
        }

        foreach ($hidden as $name) {
            if (! is_string($name) || strlen($name) > 160) {
                return false;
            }
        }

        return count(array_unique($hidden)) === count($hidden);
    }
}
