<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        DB::table('alert_rules')->insertOrIgnore([
            'rule_key' => 'host_oom',
            'name' => 'Системное завершение процессов по OOM',
            'description' => 'Новый рост Linux oom_kill counter из /proc/vmstat. Не является классификацией CUDA OOM.',
            'metric_key' => 'oom_kill_total',
            'comparator' => 'event',
            'warning_threshold' => null,
            'critical_threshold' => null,
            'hysteresis' => 0,
            'hold_seconds' => 0,
            'recovery_seconds' => 60,
            'enabled' => true,
            'supported' => true,
            'unsupported_reason' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        DB::table('alert_rule_states')->whereIn('alert_rule_id', DB::table('alert_rules')->select('id')->where('rule_key', 'host_oom'))->delete();
        DB::table('alert_incidents')->whereIn('alert_rule_id', DB::table('alert_rules')->select('id')->where('rule_key', 'host_oom'))->delete();
        DB::table('alert_rules')->where('rule_key', 'host_oom')->delete();
    }
};
