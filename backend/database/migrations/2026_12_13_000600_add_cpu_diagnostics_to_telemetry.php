<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('system_samples', function (Blueprint $table): void {
            $table->decimal('cpu_user_percent', 5, 2)->nullable();
            $table->decimal('cpu_system_percent', 5, 2)->nullable();
            $table->decimal('cpu_idle_percent', 5, 2)->nullable();
            $table->decimal('cpu_iowait_percent', 5, 2)->nullable();
            $table->decimal('cpu_steal_percent', 5, 2)->nullable();
            $table->unsignedInteger('thread_count')->nullable();
            $table->unsignedBigInteger('swap_in_bytes_total')->nullable();
            $table->unsignedBigInteger('swap_out_bytes_total')->nullable();
            $table->unsignedBigInteger('oom_kill_total')->nullable();
        });

        Schema::table('cpu_core_samples', function (Blueprint $table): void {
            $table->decimal('frequency_mhz', 8, 2)->nullable();
            $table->decimal('temperature_c', 6, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('cpu_core_samples', function (Blueprint $table): void {
            $table->dropColumn(['frequency_mhz', 'temperature_c']);
        });
        Schema::table('system_samples', function (Blueprint $table): void {
            $table->dropColumn([
                'cpu_user_percent', 'cpu_system_percent', 'cpu_idle_percent', 'cpu_iowait_percent',
                'cpu_steal_percent', 'thread_count', 'swap_in_bytes_total', 'swap_out_bytes_total', 'oom_kill_total',
            ]);
        });
    }
};
