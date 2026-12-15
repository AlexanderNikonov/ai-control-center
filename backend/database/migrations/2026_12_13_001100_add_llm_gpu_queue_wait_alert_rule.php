<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        DB::table('alert_rules')->insertOrIgnore([
            'rule_key' => 'llm_gpu_queue_wait',
            'name' => 'Длительное ожидание GPU',
            'description' => 'Время от готовности тела запроса до выдачи GPU lease превышает порог. Ожидание учитывается отдельно от backend first output и не является end-to-end TTFT.',
            'metric_key' => 'llm_gpu_queue_wait_ms',
            'comparator' => 'gte',
            'warning_threshold' => 5000,
            'critical_threshold' => 20000,
            'hysteresis' => 500,
            'hold_seconds' => 15,
            'recovery_seconds' => 30,
            'enabled' => false,
            'supported' => true,
            'unsupported_reason' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        $ruleIds = DB::table('alert_rules')->where('rule_key', 'llm_gpu_queue_wait')->pluck('id');
        if ($ruleIds->isNotEmpty()) {
            DB::table('alert_rule_states')->whereIn('alert_rule_id', $ruleIds)->delete();
            DB::table('alert_incidents')->whereIn('alert_rule_id', $ruleIds)->delete();
            DB::table('alert_rules')->whereIn('id', $ruleIds)->delete();
        }
    }
};
