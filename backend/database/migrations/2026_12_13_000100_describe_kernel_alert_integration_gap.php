<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('alert_rules')->where('rule_key', 'nvidia_xid')->update([
            'description' => 'Нормализованные NVIDIA Xid сохраняются из kernel journal; создание инцидентов по этим событиям будет включено после проверки evaluator.',
            'unsupported_reason' => 'Источник Xid собран, но правило инцидентов ещё не подключено к нормализованным kernel-событиям.',
            'updated_at' => now('UTC'),
        ]);
        DB::table('alert_rules')->where('rule_key', 'pcie_aer')->update([
            'description' => 'Нормализованные PCIe AER сохраняются из kernel journal; создание инцидентов по этим событиям будет включено после проверки evaluator.',
            'unsupported_reason' => 'Источник AER собран, но правило инцидентов ещё не подключено к нормализованным kernel-событиям.',
            'updated_at' => now('UTC'),
        ]);
    }

    public function down(): void
    {
        DB::table('alert_rules')->where('rule_key', 'nvidia_xid')->update([
            'description' => 'Сбор kernel-журнала и безопасная классификация NVIDIA Xid пока не подключены к журналу телеметрии.',
            'unsupported_reason' => 'Существующий сборщик журналов хранит только безопасные поля systemd unit allowlist и не читает kernel MESSAGE.',
            'updated_at' => now('UTC'),
        ]);
        DB::table('alert_rules')->where('rule_key', 'pcie_aer')->update([
            'description' => 'Сбор kernel-журнала и классификация PCIe AER пока не подключены.',
            'unsupported_reason' => 'Kernel journal пока не включён в фиксированный источник Host Agent.',
            'updated_at' => now('UTC'),
        ]);
    }
};
