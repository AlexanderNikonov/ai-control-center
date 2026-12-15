<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('alert_rules')->whereIn('rule_key', ['nvidia_xid', 'pcie_aer'])->update([
            'description' => 'Свежие нормализованные kernel events открывают сгруппированный инцидент; Xid/AER message не сохраняется.',
            'metric_key' => 'kernel_event',
            'comparator' => 'event',
            'warning_threshold' => null,
            'critical_threshold' => null,
            'hysteresis' => 0,
            'hold_seconds' => 0,
            'recovery_seconds' => 60,
            'supported' => true,
            'unsupported_reason' => null,
            'enabled' => true,
            'updated_at' => now('UTC'),
        ]);
    }

    public function down(): void
    {
        DB::table('alert_rules')->where('rule_key', 'nvidia_xid')->update([
            'description' => 'Сбор kernel-журнала и безопасная классификация NVIDIA Xid пока не подключены к журналу телеметрии.',
            'metric_key' => 'journal_classifier', 'comparator' => 'unsupported',
            'supported' => false, 'unsupported_reason' => 'Kernel events are not connected to the alert evaluator.',
            'enabled' => false, 'updated_at' => now('UTC'),
        ]);
        DB::table('alert_rules')->where('rule_key', 'pcie_aer')->update([
            'description' => 'Сбор kernel-журнала и классификация PCIe AER пока не подключены.',
            'metric_key' => 'journal_classifier', 'comparator' => 'unsupported',
            'supported' => false, 'unsupported_reason' => 'Kernel events are not connected to the alert evaluator.',
            'enabled' => false, 'updated_at' => now('UTC'),
        ]);
    }
};
