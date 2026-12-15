<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cpu_core_samples', function (Blueprint $table): void {
            $table->id();
            $table->uuid('server_id');
            $table->unsignedSmallInteger('core_index');
            $table->timestamp('sampled_at', 6);
            $table->decimal('usage_percent', 5, 2)->nullable();
            $table->timestamps(6);
            $table->unique(['server_id', 'core_index', 'sampled_at']);
            $table->index(['server_id', 'sampled_at']);
            $table->foreign('server_id')->references('id')->on('telemetry_servers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cpu_core_samples');
    }
};
