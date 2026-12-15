<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('gpu_metrics', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('gpu_index');
            $table->string('gpu_name');
            $table->string('gpu_uuid');
            $table->string('pci_bus_id');
            $table->string('driver_version');
            $table->string('compute_capability');
            $table->unsignedInteger('temperature');
            $table->unsignedInteger('power_usage');
            $table->unsignedInteger('power_limit');
            $table->unsignedInteger('memory_total');
            $table->unsignedInteger('memory_used');
            $table->unsignedInteger('memory_free');
            $table->unsignedInteger('gpu_utilization');
            $table->string('pstate');
            $table->unsignedInteger('fan_speed');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('gpu_metrics');
    }
};
