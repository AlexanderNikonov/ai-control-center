<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('llm_requests', function (Blueprint $table): void {
            $table->id();
            $table->uuid('server_id');
            $table->uuid('request_id');
            $table->string('model_id', 191)->nullable();
            $table->string('endpoint', 32);
            $table->string('client_source', 32)->default('unknown');
            $table->string('status', 24)->default('in_progress');
            $table->timestamp('started_at', 6);
            $table->timestamp('finished_at', 6)->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedInteger('backend_first_output_ms')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('error_code', 40)->nullable();
            $table->timestamps(6);
            $table->unique(['server_id', 'request_id'], 'llm_requests_dedupe');
            $table->index(['server_id', 'started_at'], 'llm_requests_period');
            $table->index(['server_id', 'model_id', 'started_at'], 'llm_requests_model_period');
            $table->index(['server_id', 'status', 'started_at'], 'llm_requests_status_period');
            $table->foreign('server_id')->references('id')->on('telemetry_servers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('llm_requests');
    }
};
