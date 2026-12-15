<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('container_samples', function (Blueprint $table): void {
            // Append-only columns keep the production ALTER eligible for an
            // instant add-column operation on supported InnoDB versions.
            $table->boolean('docker_metadata_available')->default(false);
            $table->string('docker_name', 160)->nullable();
            $table->string('docker_image', 256)->nullable();
            $table->string('docker_state', 24)->nullable();
            $table->string('docker_health', 24)->nullable();
            $table->unsignedInteger('docker_restart_count')->nullable();
            $table->timestamp('docker_started_at', 6)->nullable();
            foreach ([
                'network_rx_bytes_total', 'network_tx_bytes_total', 'network_rx_packets_total', 'network_tx_packets_total',
                'network_rx_errors_total', 'network_tx_errors_total', 'network_rx_dropped_total', 'network_tx_dropped_total',
            ] as $column) {
                $table->unsignedBigInteger($column)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('container_samples', function (Blueprint $table): void {
            $table->dropColumn([
                'docker_metadata_available', 'docker_name', 'docker_image', 'docker_state', 'docker_health',
                'docker_restart_count', 'docker_started_at', 'network_rx_bytes_total', 'network_tx_bytes_total',
                'network_rx_packets_total', 'network_tx_packets_total', 'network_rx_errors_total', 'network_tx_errors_total',
                'network_rx_dropped_total', 'network_tx_dropped_total',
            ]);
        });
    }
};
