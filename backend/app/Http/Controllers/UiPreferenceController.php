<?php

namespace App\Http\Controllers;

use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class UiPreferenceController extends Controller
{
    private const THEMES = ['light', 'dark', 'system'];

    public function show(Request $request): JsonResponse
    {
        $value = DB::table('user_preferences')
            ->where('user_id', $request->user()->id)
            ->where('key', 'ui_appearance')
            ->value('value');
        $stored = is_string($value) ? json_decode($value, true) : null;
        $theme = is_array($stored) && in_array($stored['theme'] ?? null, self::THEMES, true)
            ? $stored['theme']
            : 'system';

        return response()->json(['success' => true, 'data' => ['theme' => $theme]]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate(['theme' => ['required', 'string', Rule::in(self::THEMES)]]);
        $now = now();
        $value = json_encode(['theme' => $validated['theme']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        DB::table('user_preferences')->upsert([[
            'user_id' => $request->user()->id,
            'key' => 'ui_appearance',
            'value' => $value,
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['user_id', 'key'], ['value', 'updated_at']);

        return response()->json(['success' => true, 'data' => ['theme' => $validated['theme']]]);
    }

    public function showTimezone(Request $request): JsonResponse
    {
        $value = DB::table('user_preferences')
            ->where('user_id', $request->user()->id)
            ->where('key', 'ui_timezone')
            ->value('value');
        $stored = is_string($value) ? json_decode($value, true) : null;
        $timezone = is_array($stored) && $this->isValidTimezone($stored['timezone'] ?? null)
            ? $stored['timezone']
            : 'system';

        return response()->json(['success' => true, 'data' => ['timezone' => $timezone]]);
    }

    public function updateTimezone(Request $request): JsonResponse
    {
        $zones = array_merge(['system', 'UTC'], DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC));
        $validated = $request->validate([
            'timezone' => ['required', 'string', 'max:64', Rule::in(array_values(array_unique($zones)))],
        ]);
        $now = now();
        $value = json_encode(['timezone' => $validated['timezone']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        DB::table('user_preferences')->upsert([[
            'user_id' => $request->user()->id,
            'key' => 'ui_timezone',
            'value' => $value,
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['user_id', 'key'], ['value', 'updated_at']);

        return response()->json(['success' => true, 'data' => ['timezone' => $validated['timezone']]]);
    }

    private function isValidTimezone(mixed $timezone): bool
    {
        return is_string($timezone) && in_array($timezone, array_merge(['system', 'UTC'], DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC)), true);
    }
}
