<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telemetry_rollups', function (Blueprint $table): void {
            $table->id();
            $table->uuid('server_id');
            $table->string('source', 24);
            $table->string('entity_id', 128);
            $table->unsignedInteger('bucket_seconds');
            $table->timestamp('bucket_at', 6);
            $table->unsignedInteger('sample_count');
            $table->json('metrics');
            $table->timestamps(6);
            $table->unique(['server_id', 'source', 'entity_id', 'bucket_seconds', 'bucket_at'], 'telemetry_rollups_unique_bucket');
            $table->index(['server_id', 'source', 'bucket_seconds', 'bucket_at'], 'telemetry_rollups_period');
            $table->foreign('server_id')->references('id')->on('telemetry_servers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telemetry_rollups');
    }
};
