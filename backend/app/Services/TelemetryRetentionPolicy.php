<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class TelemetryRetentionPolicy
{
    public function defaults(): array
    {
        return [
            'raw_days' => self::bounded((int) config('telemetry.raw_retention_days', 7), 7, 30),
            'model_sample_days' => self::bounded((int) config('telemetry.model_sample_retention_days', 7), 7, 30),
            'process_days' => self::bounded((int) config('telemetry.process_lifecycle_retention_days', 365), 90, 3650),
            'model_event_days' => self::bounded((int) config('telemetry.model_event_retention_days', 365), 90, 3650),
            'journal_days' => self::bounded((int) config('telemetry.journal_event_retention_days', 365), 90, 3650),
            'request_days' => self::bounded((int) config('telemetry.request_retention_days', 365), 90, 3650),
            'incident_days' => self::bounded((int) config('telemetry.incident_retention_days', 365), 90, 3650),
            'storage_sample_days' => self::bounded((int) config('telemetry.storage_sample_retention_days', 400), 365, 3650),
            'rollup_days' => [
                60 => self::bounded((int) config('telemetry.rollup_retention_days.60', 90), 30, 365),
                900 => self::bounded((int) config('telemetry.rollup_retention_days.900', 365), 90, 1095),
                3600 => self::bounded((int) config('telemetry.rollup_retention_days.3600', 1825), 365, 3650),
                86400 => self::bounded((int) config('telemetry.rollup_retention_days.86400', 3650), 365, 3650),
            ],
        ];
    }

    public function current(): array
    {
        $defaults = $this->defaults();
        $stored = DB::table('settings')->where('key', 'telemetry_retention_policy')->value('value');
        $decoded = is_string($stored) ? json_decode($stored, true) : null;
        if (! is_array($decoded)) {
            return $defaults;
        }

        foreach (array_keys($defaults) as $key) {
            if ($key === 'rollup_days' && is_array($decoded[$key] ?? null)) {
                foreach (array_keys($defaults[$key]) as $tier) {
                    if (isset($decoded[$key][$tier]) && is_int($decoded[$key][$tier])) {
                        [$minimum, $maximum] = match ((string) $tier) {
                            '60' => [30, 365], '900' => [90, 1095], '3600', '86400' => [365, 3650],
                            default => [PHP_INT_MAX, 0],
                        };
                        $defaults[$key][$tier] = self::bounded($decoded[$key][$tier], $minimum, $maximum);
                    }
                }
            } elseif (isset($decoded[$key]) && is_int($decoded[$key])) {
                [$minimum, $maximum] = match ($key) {
                    'raw_days', 'model_sample_days' => [7, 30],
                    'process_days', 'model_event_days', 'journal_days', 'request_days', 'incident_days' => [90, 3650],
                    'storage_sample_days' => [365, 3650],
                    default => [PHP_INT_MAX, 0],
                };
                $defaults[$key] = self::bounded($decoded[$key], $minimum, $maximum);
            }
        }

        return $defaults;
    }

    public function save(array $policy): array
    {
        $now = now('UTC');
        $json = json_encode($policy, JSON_THROW_ON_ERROR);
        $exists = DB::table('settings')->where('key', 'telemetry_retention_policy')->exists();
        if ($exists) {
            DB::table('settings')->where('key', 'telemetry_retention_policy')->update(['value' => $json, 'updated_at' => $now]);
        } else {
            DB::table('settings')->insert([
                'key' => 'telemetry_retention_policy', 'value' => $json,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        return $this->current();
    }

    private static function bounded(int $value, int $minimum, int $maximum): int
    {
        return min($maximum, max($minimum, $value));
    }
}
