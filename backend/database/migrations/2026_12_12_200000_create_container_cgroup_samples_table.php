<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('container_samples', function (Blueprint $table): void {
            $table->id();
            $table->uuid('server_id');
            $table->char('container_id', 64);
            $table->timestamp('sampled_at', 6);
            $table->boolean('scope_populated')->nullable();
            $table->unsignedBigInteger('memory_current_bytes')->nullable();
            $table->unsignedBigInteger('memory_limit_bytes')->nullable();
            $table->unsignedBigInteger('cpu_usage_usec')->nullable();
            $table->unsignedBigInteger('cpu_user_usec')->nullable();
            $table->unsignedBigInteger('cpu_system_usec')->nullable();
            $table->unsignedBigInteger('cpu_nr_periods')->nullable();
            $table->unsignedBigInteger('cpu_nr_throttled')->nullable();
            $table->unsignedBigInteger('cpu_throttled_usec')->nullable();
            $table->unsignedInteger('pids_current')->nullable();
            $table->unsignedInteger('pids_limit')->nullable();
            $table->unsignedBigInteger('io_read_bytes_total')->nullable();
            $table->unsignedBigInteger('io_written_bytes_total')->nullable();
            $table->unsignedBigInteger('io_read_operations_total')->nullable();
            $table->unsignedBigInteger('io_write_operations_total')->nullable();
            $table->timestamps(6);
            $table->unique(['server_id', 'container_id', 'sampled_at'], 'container_samples_unique');
            $table->index(['server_id', 'sampled_at'], 'container_samples_period');
            $table->index(['server_id', 'container_id', 'sampled_at'], 'container_samples_entity_period');
            $table->foreign('server_id')->references('id')->on('telemetry_servers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('container_samples');
    }
};
