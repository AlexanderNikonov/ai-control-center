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
        Schema::create('system_metrics', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('cpu_usage');
            $table->unsignedInteger('memory_used');
            $table->unsignedInteger('memory_total');
            $table->unsignedInteger('disk_used');
            $table->unsignedInteger('disk_total');
            $table->unsignedInteger('network_rx');
            $table->unsignedInteger('network_tx');
            $table->unsignedInteger('load_1');
            $table->unsignedInteger('load_5');
            $table->unsignedInteger('load_15');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('system_metrics');
    }
};
