<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('disk_samples', function (Blueprint $table): void {
            $table->unsignedBigInteger('read_time_ms_total')->nullable()->after('read_operations_total');
            $table->unsignedBigInteger('write_time_ms_total')->nullable()->after('write_operations_total');
        });
    }

    public function down(): void
    {
        Schema::table('disk_samples', function (Blueprint $table): void {
            $table->dropColumn(['read_time_ms_total', 'write_time_ms_total']);
        });
    }
};
