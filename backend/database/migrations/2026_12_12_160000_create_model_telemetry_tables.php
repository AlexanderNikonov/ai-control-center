<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('model_inventory', function (Blueprint $table): void {
            $table->id();
            $table->uuid('server_id');
            $table->string('model_id', 191);
            $table->string('display_name', 191);
            $table->string('status', 24)->default('unknown');
            $table->string('source_state', 48)->nullable();
            $table->string('model_path', 512)->nullable();
            $table->unsignedInteger('context_configured')->nullable();
            $table->unsignedInteger('max_output_configured')->nullable();
            $table->unsignedInteger('batch_size')->nullable();
            $table->unsignedInteger('ubatch_size')->nullable();
            $table->unsignedSmallInteger('parallel_slots')->nullable();
            $table->json('configuration')->nullable();
            $table->timestamp('first_seen_at', 6);
            $table->timestamp('last_seen_at', 6)->index();
            $table->timestamps(6);
            $table->unique(['server_id', 'model_id']);
            $table->index(['server_id', 'status']);
            $table->foreign('server_id')->references('id')->on('telemetry_servers')->cascadeOnDelete();
        });

        Schema::create('model_runtime_samples', function (Blueprint $table): void {
            $table->id();
            $table->uuid('server_id');
            $table->string('model_id', 191);
            $table->timestamp('sampled_at', 6);
            $table->string('status', 24);
            $table->unsignedSmallInteger('active_slots')->nullable();
            $table->unsignedSmallInteger('context_per_slot')->nullable();
            $table->unsignedBigInteger('prompt_tokens_total')->nullable();
            $table->unsignedBigInteger('prompt_tokens_cached_total')->nullable();
            $table->unsignedBigInteger('decode_tokens_total')->nullable();
            $table->unsignedInteger('requests_processing')->nullable();
            $table->unsignedInteger('requests_deferred')->nullable();
            $table->decimal('prompt_seconds_total', 16, 6)->nullable();
            $table->decimal('decode_seconds_total', 16, 6)->nullable();
            $table->timestamps(6);
            $table->unique(['server_id', 'model_id', 'sampled_at'], 'model_runtime_unique_sample');
            $table->index(['server_id', 'sampled_at']);
            $table->index(['server_id', 'model_id', 'sampled_at'], 'model_runtime_period');
            $table->foreign(['server_id', 'model_id'])->references(['server_id', 'model_id'])
                ->on('model_inventory')->cascadeOnDelete();
        });

        Schema::create('model_lifecycle_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('server_id');
            $table->string('model_id', 191);
            $table->string('event_key', 64)->unique();
            $table->string('event_type', 32);
            $table->string('from_status', 24)->nullable();
            $table->string('to_status', 24);
            $table->timestamp('observed_at', 6);
            $table->string('source', 48)->default('llama-router');
            $table->timestamps(6);
            $table->index(['server_id', 'observed_at']);
            $table->index(['server_id', 'model_id', 'observed_at']);
            $table->foreign(['server_id', 'model_id'])->references(['server_id', 'model_id'])
                ->on('model_inventory')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('model_lifecycle_events');
        Schema::dropIfExists('model_runtime_samples');
        Schema::dropIfExists('model_inventory');
    }
};
