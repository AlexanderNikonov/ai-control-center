<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('alert_rules')->where('rule_key', 'cuda_oom')->update([
            'name' => 'CUDA: нехватка видеопамяти',
            'description' => 'Критическая ошибка выделения CUDA memory распознана по ограниченному JSON error payload llama.cpp. Сохраняется только фиксированный код cuda_oom; исходное сообщение не сохраняется.',
            'metric_key' => 'cuda_oom_events_5m',
            'comparator' => 'event',
            'warning_threshold' => null,
            'critical_threshold' => null,
            'hysteresis' => 0,
            'hold_seconds' => 0,
            'recovery_seconds' => 60,
            'enabled' => true,
            'supported' => true,
            'unsupported_reason' => null,
            'updated_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
    }

    public function down(): void
    {
        DB::table('alert_rules')->where('rule_key', 'cuda_oom')->update([
            'name' => 'CUDA Out of Memory',
            'description' => 'Достоверные структурированные события CUDA OOM пока не доступны.',
            'metric_key' => 'journal_classifier',
            'comparator' => 'unsupported',
            'warning_threshold' => null,
            'critical_threshold' => null,
            'hysteresis' => 0,
            'hold_seconds' => 0,
            'recovery_seconds' => 0,
            'enabled' => false,
            'supported' => false,
            'unsupported_reason' => 'Router не экспортирует нормализованный код CUDA OOM; журналы не классифицируются по содержимому.',
            'updated_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
    }
};
