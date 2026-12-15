<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_samples', function (Blueprint $table): void {
            $table->unsignedBigInteger('main_pid')->nullable()->after('restart_count');
            $table->unsignedBigInteger('memory_current_bytes')->nullable()->after('main_pid');
            $table->unsignedBigInteger('cpu_usage_nsec')->nullable()->after('memory_current_bytes');
            $table->timestamp('active_since', 6)->nullable()->after('cpu_usage_nsec');
        });
    }

    public function down(): void
    {
        Schema::table('service_samples', function (Blueprint $table): void {
            $table->dropColumn(['main_pid', 'memory_current_bytes', 'cpu_usage_nsec', 'active_since']);
        });
    }
};
