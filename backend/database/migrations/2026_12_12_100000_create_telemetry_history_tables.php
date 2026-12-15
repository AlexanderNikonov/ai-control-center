<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telemetry_servers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('hostname', 128)->index();
            $table->string('os', 160)->nullable();
            $table->string('kernel', 160)->nullable();
            $table->timestamp('first_seen_at', 6);
            $table->timestamp('last_seen_at', 6)->index();
            $table->timestamps(6);
        });

        Schema::create('gpu_inventory', function (Blueprint $table): void {
            $table->id();
            $table->uuid('server_id');
            $table->string('gpu_uuid', 128);
            $table->unsignedSmallInteger('gpu_index')->nullable();
            $table->string('name', 160);
            $table->string('pci_bus_id', 32)->nullable();
            $table->string('driver_version', 64)->nullable();
            $table->string('compute_capability', 24)->nullable();
            $table->string('vbios_version', 64)->nullable();
            $table->unsignedBigInteger('memory_total_bytes')->nullable();
            $table->timestamp('first_seen_at', 6);
            $table->timestamp('last_seen_at', 6)->index();
            $table->timestamps(6);
            $table->unique(['server_id', 'gpu_uuid']);
            $table->index(['server_id', 'gpu_index']);
            $table->foreign('server_id')->references('id')->on('telemetry_servers')->cascadeOnDelete();
        });

        Schema::create('system_samples', function (Blueprint $table): void {
            $table->id();
            $table->uuid('server_id');
            $table->timestamp('sampled_at', 6);
            $table->decimal('cpu_usage_percent', 5, 2)->nullable();
            $table->decimal('cpu_temperature_c', 6, 2)->nullable();
            $table->unsignedBigInteger('uptime_seconds')->nullable();
            $table->unsignedBigInteger('memory_total_bytes')->nullable();
            $table->unsignedBigInteger('memory_used_bytes')->nullable();
            $table->unsignedBigInteger('memory_available_bytes')->nullable();
            $table->unsignedBigInteger('memory_free_bytes')->nullable();
            $table->unsignedBigInteger('swap_total_bytes')->nullable();
            $table->unsignedBigInteger('swap_used_bytes')->nullable();
            $table->decimal('load_1', 9, 3)->nullable();
            $table->decimal('load_5', 9, 3)->nullable();
            $table->decimal('load_15', 9, 3)->nullable();
            $table->unsignedBigInteger('root_disk_total_bytes')->nullable();
            $table->unsignedBigInteger('root_disk_used_bytes')->nullable();
            $table->unsignedBigInteger('root_disk_free_bytes')->nullable();
            $table->unsignedBigInteger('ai_disk_total_bytes')->nullable();
            $table->unsignedBigInteger('ai_disk_used_bytes')->nullable();
            $table->unsignedBigInteger('ai_disk_free_bytes')->nullable();
            $table->unsignedInteger('process_count')->nullable();
            $table->timestamps(6);
            $table->unique(['server_id', 'sampled_at']);
            $table->index(['server_id', 'sampled_at']);
            $table->foreign('server_id')->references('id')->on('telemetry_servers')->cascadeOnDelete();
        });

        Schema::create('gpu_samples', function (Blueprint $table): void {
            $table->id();
            $table->uuid('server_id');
            $table->string('gpu_uuid', 128);
            $table->timestamp('sampled_at', 6);
            $table->decimal('temperature_c', 6, 2)->nullable();
            $table->decimal('memory_temperature_c', 6, 2)->nullable();
            $table->decimal('hotspot_temperature_c', 6, 2)->nullable();
            $table->decimal('gpu_utilization_percent', 5, 2)->nullable();
            $table->decimal('memory_utilization_percent', 5, 2)->nullable();
            $table->unsignedBigInteger('memory_total_bytes')->nullable();
            $table->unsignedBigInteger('memory_used_bytes')->nullable();
            $table->unsignedBigInteger('memory_free_bytes')->nullable();
            $table->decimal('power_usage_watts', 10, 3)->nullable();
            $table->decimal('power_limit_watts', 10, 3)->nullable();
            $table->unsignedInteger('fan_speed_percent')->nullable();
            $table->unsignedInteger('graphics_clock_mhz')->nullable();
            $table->unsignedInteger('memory_clock_mhz')->nullable();
            $table->string('pstate', 8)->nullable();
            $table->unsignedTinyInteger('pcie_generation_current')->nullable();
            $table->unsignedTinyInteger('pcie_generation_max')->nullable();
            $table->unsignedTinyInteger('pcie_width_current')->nullable();
            $table->unsignedTinyInteger('pcie_width_max')->nullable();
            $table->unsignedBigInteger('pcie_rx_bytes_total')->nullable();
            $table->unsignedBigInteger('pcie_tx_bytes_total')->nullable();
            $table->string('throttle_reasons', 255)->nullable();
            $table->timestamps(6);
            $table->unique(['server_id', 'gpu_uuid', 'sampled_at']);
            $table->index(['server_id', 'sampled_at']);
            $table->index(['server_id', 'gpu_uuid', 'sampled_at']);
            $table->foreign(['server_id', 'gpu_uuid'])
                ->references(['server_id', 'gpu_uuid'])->on('gpu_inventory')->cascadeOnDelete();
        });

        Schema::create('gpu_process_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->uuid('server_id');
            $table->timestamp('sampled_at', 6);
            $table->unsignedInteger('process_count');
            $table->timestamps(6);
            $table->unique(['server_id', 'sampled_at']);
            $table->index(['server_id', 'sampled_at']);
            $table->foreign('server_id')->references('id')->on('telemetry_servers')->cascadeOnDelete();
        });

        Schema::create('gpu_process_lifecycles', function (Blueprint $table): void {
            $table->id();
            $table->uuid('server_id');
            $table->string('process_key', 64);
            $table->string('gpu_uuid', 128);
            $table->unsignedBigInteger('pid');
            $table->string('boot_id', 64);
            $table->unsignedBigInteger('process_start_ticks')->nullable();
            $table->boolean('identity_confident')->default(false);
            $table->string('process_name', 160);
            $table->string('service_unit', 160)->nullable();
            $table->string('container_id', 96)->nullable();
            $table->string('model_id', 191)->nullable();
            $table->string('workload_type', 24)->default('unknown');
            $table->timestamp('process_started_at', 6)->nullable();
            $table->timestamp('first_seen_at', 6);
            $table->timestamp('last_seen_at', 6)->index();
            $table->timestamp('ended_observed_at', 6)->nullable()->index();
            $table->unsignedBigInteger('peak_vram_bytes')->nullable();
            $table->timestamps(6);
            $table->unique(['server_id', 'process_key']);
            $table->index(['server_id', 'gpu_uuid', 'first_seen_at']);
            $table->foreign(['server_id', 'gpu_uuid'])
                ->references(['server_id', 'gpu_uuid'])->on('gpu_inventory')->cascadeOnDelete();
        });

        Schema::create('gpu_process_samples', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('process_lifecycle_id');
            $table->timestamp('sampled_at', 6);
            $table->unsignedBigInteger('used_vram_bytes')->nullable();
            $table->decimal('gpu_utilization_percent', 5, 2)->nullable();
            $table->timestamps(6);
            $table->unique(['process_lifecycle_id', 'sampled_at']);
            $table->index(['sampled_at', 'process_lifecycle_id']);
            $table->foreign('process_lifecycle_id')->references('id')->on('gpu_process_lifecycles')->cascadeOnDelete();
        });

        Schema::create('network_samples', function (Blueprint $table): void {
            $table->id();
            $table->uuid('server_id');
            $table->string('interface_name', 64);
            $table->timestamp('sampled_at', 6);
            $table->unsignedBigInteger('rx_bytes_total')->nullable();
            $table->unsignedBigInteger('tx_bytes_total')->nullable();
            $table->unsignedBigInteger('rx_packets_total')->nullable();
            $table->unsignedBigInteger('tx_packets_total')->nullable();
            $table->unsignedBigInteger('rx_errors_total')->nullable();
            $table->unsignedBigInteger('tx_errors_total')->nullable();
            $table->unsignedBigInteger('rx_dropped_total')->nullable();
            $table->unsignedBigInteger('tx_dropped_total')->nullable();
            $table->timestamps(6);
            $table->unique(['server_id', 'interface_name', 'sampled_at']);
            $table->index(['server_id', 'sampled_at']);
            $table->foreign('server_id')->references('id')->on('telemetry_servers')->cascadeOnDelete();
        });

        Schema::create('disk_samples', function (Blueprint $table): void {
            $table->id();
            $table->uuid('server_id');
            $table->string('device_name', 64);
            $table->timestamp('sampled_at', 6);
            $table->unsignedBigInteger('read_bytes_total')->nullable();
            $table->unsignedBigInteger('written_bytes_total')->nullable();
            $table->unsignedBigInteger('read_operations_total')->nullable();
            $table->unsignedBigInteger('write_operations_total')->nullable();
            $table->unsignedBigInteger('io_time_ms_total')->nullable();
            $table->timestamps(6);
            $table->unique(['server_id', 'device_name', 'sampled_at']);
            $table->index(['server_id', 'sampled_at']);
            $table->foreign('server_id')->references('id')->on('telemetry_servers')->cascadeOnDelete();
        });

        Schema::create('service_samples', function (Blueprint $table): void {
            $table->id();
            $table->uuid('server_id');
            $table->string('unit', 160);
            $table->timestamp('sampled_at', 6);
            $table->string('load_state', 24)->nullable();
            $table->string('active_state', 24)->nullable();
            $table->string('sub_state', 32)->nullable();
            $table->string('unit_file_state', 32)->nullable();
            $table->unsignedInteger('restart_count')->nullable();
            $table->timestamps(6);
            $table->unique(['server_id', 'unit', 'sampled_at']);
            $table->index(['server_id', 'sampled_at']);
            $table->foreign('server_id')->references('id')->on('telemetry_servers')->cascadeOnDelete();
        });

        Schema::create('telemetry_collector_health', function (Blueprint $table): void {
            $table->uuid('server_id')->primary();
            $table->string('status', 24)->default('starting');
            $table->timestamp('last_attempt_at', 6)->nullable();
            $table->timestamp('last_success_at', 6)->nullable();
            $table->string('last_error_code', 96)->nullable();
            $table->unsignedInteger('consecutive_errors')->default(0);
            $table->unsignedInteger('queued_snapshots')->default(0);
            $table->unsignedBigInteger('queued_bytes')->default(0);
            $table->unsignedBigInteger('dropped_samples')->default(0);
            $table->unsignedBigInteger('persisted_snapshots')->default(0);
            $table->timestamp('updated_at', 6);
            $table->foreign('server_id')->references('id')->on('telemetry_servers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telemetry_collector_health');
        Schema::dropIfExists('service_samples');
        Schema::dropIfExists('disk_samples');
        Schema::dropIfExists('network_samples');
        Schema::dropIfExists('gpu_process_samples');
        Schema::dropIfExists('gpu_process_lifecycles');
        Schema::dropIfExists('gpu_process_snapshots');
        Schema::dropIfExists('gpu_samples');
        Schema::dropIfExists('system_samples');
        Schema::dropIfExists('gpu_inventory');
        Schema::dropIfExists('telemetry_servers');
    }
};
