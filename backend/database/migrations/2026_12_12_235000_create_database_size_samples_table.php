<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('database_size_samples', function (Blueprint $table): void {
            $table->id();
            $table->uuid('server_id');
            $table->timestamp('sampled_at', 6);
            $table->string('schema_name', 128);
            $table->unsignedSmallInteger('table_count');
            $table->unsignedBigInteger('estimated_row_count');
            $table->unsignedBigInteger('data_bytes');
            $table->unsignedBigInteger('index_bytes');
            $table->unsignedBigInteger('ai_disk_free_bytes')->nullable();
            $table->timestamps(6);
            $table->unique(['server_id', 'sampled_at']);
            $table->index(['server_id', 'sampled_at']);
            $table->foreign('server_id')->references('id')->on('telemetry_servers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('database_size_samples');
    }
};
