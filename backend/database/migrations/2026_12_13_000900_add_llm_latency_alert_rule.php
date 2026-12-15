<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('llm_requests', function (Blueprint $table): void {
            $table->index('started_at', 'llm_requests_started_at');
            $table->index(['server_id', 'status', 'finished_at'], 'llm_requests_status_finished');
        });
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        DB::table('alert_rules')->insertOrIgnore([
            'rule_key' => 'llm_backend_first_output',
            'name' => 'Медленный первый вывод LLM',
            'description' => 'Время до первого SSE-вывода после получения GPU-слота превышает порог. Ожидание в очереди не включено; это не end-to-end TTFT.',
            'metric_key' => 'backend_first_output_ms',
            'comparator' => 'gte',
            'warning_threshold' => 30000,
            'critical_threshold' => 60000,
            'hysteresis' => 5000,
            'hold_seconds' => 15,
            'recovery_seconds' => 30,
            'enabled' => false,
            'supported' => true,
            'unsupported_reason' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('alert_rules')->insertOrIgnore([
            'rule_key' => 'llm_request_error_spike',
            'name' => 'Всплеск ошибок LLM',
            'description' => 'Количество завершённых LLM-запросов со статусом error за последние пять минут для модели превышает порог. Содержимое запросов и error payload не сохраняются.',
            'metric_key' => 'llm_error_count_5m',
            'comparator' => 'gte',
            'warning_threshold' => 3,
            'critical_threshold' => 8,
            'hysteresis' => 1,
            'hold_seconds' => 30,
            'recovery_seconds' => 60,
            'enabled' => false,
            'supported' => true,
            'unsupported_reason' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        $ruleIds = DB::table('alert_rules')->whereIn('rule_key', [
            'llm_backend_first_output', 'llm_request_error_spike',
        ])->pluck('id');
        if ($ruleIds->isNotEmpty()) {
            DB::table('alert_rule_states')->whereIn('alert_rule_id', $ruleIds)->delete();
            DB::table('alert_incidents')->whereIn('alert_rule_id', $ruleIds)->delete();
            DB::table('alert_rules')->whereIn('id', $ruleIds)->delete();
        }
        Schema::table('llm_requests', function (Blueprint $table): void {
            $table->dropIndex('llm_requests_started_at');
            $table->dropIndex('llm_requests_status_finished');
        });
    }
};
