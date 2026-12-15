<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alert_rules', function (Blueprint $table): void {
            $table->id();
            $table->string('rule_key', 64)->unique();
            $table->string('name', 160);
            $table->string('description', 500);
            $table->string('metric_key', 64);
            $table->string('comparator', 24);
            $table->decimal('warning_threshold', 22, 6)->nullable();
            $table->decimal('critical_threshold', 22, 6)->nullable();
            $table->decimal('hysteresis', 22, 6)->default(0);
            $table->unsignedSmallInteger('hold_seconds')->default(30);
            $table->unsignedSmallInteger('recovery_seconds')->default(30);
            $table->boolean('enabled')->default(true);
            $table->boolean('supported')->default(true);
            $table->string('unsupported_reason', 500)->nullable();
            $table->timestamps(6);
            $table->index(['supported', 'enabled']);
        });

        Schema::create('alert_rule_states', function (Blueprint $table): void {
            $table->id();
            $table->uuid('server_id');
            $table->foreignId('alert_rule_id')->constrained('alert_rules')->cascadeOnDelete();
            $table->string('entity_key', 191)->default('server');
            $table->string('candidate_severity', 16)->nullable();
            $table->timestamp('candidate_since', 6)->nullable();
            $table->unsignedBigInteger('active_incident_id')->nullable();
            $table->timestamp('recovering_since', 6)->nullable();
            $table->decimal('last_value', 22, 6)->nullable();
            $table->string('last_source_state', 48)->nullable();
            $table->timestamp('last_evaluated_at', 6)->nullable();
            $table->timestamps(6);
            $table->unique(['server_id', 'alert_rule_id', 'entity_key'], 'alert_state_entity_unique');
            $table->index(['server_id', 'last_evaluated_at']);
            $table->foreign('server_id')->references('id')->on('telemetry_servers')->cascadeOnDelete();
        });

        Schema::create('alert_incidents', function (Blueprint $table): void {
            $table->id();
            $table->uuid('server_id');
            $table->foreignId('alert_rule_id')->constrained('alert_rules')->restrictOnDelete();
            $table->string('fingerprint', 64);
            $table->string('entity_key', 191)->default('server');
            $table->string('severity', 16);
            $table->string('status', 16)->default('active');
            $table->decimal('observed_value', 22, 6)->nullable();
            $table->decimal('threshold_value', 22, 6)->nullable();
            $table->string('source_state', 48)->nullable();
            $table->timestamp('first_seen_at', 6);
            $table->timestamp('last_seen_at', 6);
            $table->timestamp('recovered_at', 6)->nullable();
            $table->timestamp('acknowledged_at', 6)->nullable();
            $table->unsignedBigInteger('acknowledged_by')->nullable();
            $table->string('acknowledgement_comment', 500)->nullable();
            $table->timestamps(6);
            $table->index(['server_id', 'status', 'severity', 'last_seen_at'], 'alert_incident_status_period');
            $table->index(['server_id', 'fingerprint', 'status'], 'alert_incident_grouping');
            $table->foreign('server_id')->references('id')->on('telemetry_servers')->cascadeOnDelete();
            $table->foreign('acknowledged_by')->references('id')->on('users')->nullOnDelete();
        });

        $now = now('UTC')->format('Y-m-d H:i:s.u');
        $rules = [
            ['gpu_temperature', 'Температура GPU', 'Температура GPU превышает порог в течение заданного времени.', 'gpu_temperature_c', 'gte', 75, 80, 5, 60, 60, true, null],
            ['gpu_vram_free', 'Свободная VRAM', 'Остаток памяти GPU ниже установленного порога; критический уровень сохраняет резерв 128 MiB.', 'gpu_vram_free_bytes', 'lte', 536870912, 268435456, 134217728, 30, 30, true, null],
            ['cpu_temperature', 'Температура CPU', 'Датчик температуры CPU доступен на этом сервере.', 'cpu_temperature_c', 'gte', 80, 90, 5, 60, 60, true, null],
            ['memory_available', 'Доступная RAM', 'Доступная оперативная память ниже порога.', 'memory_available_bytes', 'lte', 2147483648, 1073741824, 536870912, 60, 60, true, null],
            ['swap_pressure', 'Использование Swap', 'Использование swap превышает порог; при отсутствии swap правило не применяется.', 'swap_used_percent', 'gte', 80, 95, 5, 60, 60, true, null],
            ['ai_disk_free', 'Свободное место /srv/ai', 'Контроль жёсткого дискового резерва в 30 GiB.', 'ai_disk_free_bytes', 'lte', 37580963840, 32212254720, 1073741824, 30, 60, true, null],
            ['collector_stale', 'Нет свежей телеметрии', 'Последняя успешная запись collector устарела.', 'collector_age_seconds', 'gt', 30, 90, 10, 30, 30, true, null],
            ['service_unavailable', 'Служба недоступна', 'Контролируются только службы из разрешённого списка Host Agent.', 'service_active_state', 'not_active', null, null, 0, 60, 30, true, null],
            ['model_load_error', 'Ошибка загрузки модели', 'Маршрутизатор сообщил об ошибке загрузки модели.', 'model_status', 'is_error', null, null, 0, 15, 30, true, null],
            ['gpu_missing', 'Видеокарта не отвечает', 'GPU из инвентаризации отсутствует в свежем снимке.', 'gpu_presence', 'missing', null, null, 0, 30, 30, true, null],
            ['nvidia_xid', 'NVIDIA Xid', 'Сбор kernel-журнала и безопасная классификация NVIDIA Xid пока не подключены к журналу телеметрии.', 'journal_classifier', 'unsupported', null, null, 0, 0, 0, false, 'Существующий сборщик журналов хранит только безопасные поля systemd unit allowlist и не читает kernel MESSAGE.'],
            ['pcie_aer', 'PCIe AER', 'Сбор kernel-журнала и классификация PCIe AER пока не подключены.', 'journal_classifier', 'unsupported', null, null, 0, 0, 0, false, 'Kernel journal пока не включён в фиксированный источник Host Agent.'],
            ['cuda_oom', 'CUDA Out of Memory', 'Достоверные структурированные события CUDA OOM пока не доступны.', 'journal_classifier', 'unsupported', null, null, 0, 0, 0, false, 'Router не экспортирует нормализованный код CUDA OOM; журналы не классифицируются по содержимому.'],
        ];
        foreach ($rules as [$key, $name, $description, $metric, $comparator, $warning, $critical, $hysteresis, $hold, $recovery, $supported, $reason]) {
            DB::table('alert_rules')->insert([
                'rule_key' => $key, 'name' => $name, 'description' => $description,
                'metric_key' => $metric, 'comparator' => $comparator,
                'warning_threshold' => $warning, 'critical_threshold' => $critical,
                'hysteresis' => $hysteresis, 'hold_seconds' => $hold,
                'recovery_seconds' => $recovery, 'enabled' => $supported,
                'supported' => $supported, 'unsupported_reason' => $reason,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('alert_incidents');
        Schema::dropIfExists('alert_rule_states');
        Schema::dropIfExists('alert_rules');
    }
};
