<?php

namespace App\Http\Controllers;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TelemetryPeriodPreferenceController extends Controller
{
    private const KEY = 'ui_telemetry_period';

    private const PERIODS = ['live', '5m', '15m', '30m', '1h', '3h', '6h', '12h', '24h', 'today', 'yesterday', '7d', '30d', '90d', 'month', 'previous-month', '1y', 'all', 'custom'];

    public function show(Request $request): JsonResponse
    {
        $json = DB::table('user_preferences')
            ->where('user_id', $request->user()->id)
            ->where('key', self::KEY)
            ->value('value');
        $stored = is_string($json) ? json_decode($json, true) : null;

        if (! $this->validStored($stored)) {
            return response()->json(['success' => true, 'data' => null]);
        }

        return response()->json(['success' => true, 'data' => [
            'period' => $stored['period'],
            'from' => $stored['from'],
            'to' => $stored['to'],
        ]]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'period' => ['required', 'string', Rule::in(self::PERIODS)],
            'from' => ['required', 'date', 'max:40'],
            'to' => ['required', 'date', 'after:from', 'max:40'],
        ]);
        $period = [
            'period' => $validated['period'],
            'from' => $this->utcIso($validated['from']),
            'to' => $this->utcIso($validated['to']),
        ];
        $now = now();
        DB::table('user_preferences')->upsert([[
            'user_id' => $request->user()->id,
            'key' => self::KEY,
            'value' => json_encode($period, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['user_id', 'key'], ['value', 'updated_at']);

        return response()->json(['success' => true, 'data' => $period]);
    }

    private function utcIso(string $value): string
    {
        return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    private function validStored(mixed $value): bool
    {
        if (! is_array($value) || ! in_array($value['period'] ?? null, self::PERIODS, true)) {
            return false;
        }

        try {
            $from = new DateTimeImmutable($value['from'] ?? '');
            $to = new DateTimeImmutable($value['to'] ?? '');
        } catch (\Throwable) {
            return false;
        }

        return $from < $to;
    }
}
