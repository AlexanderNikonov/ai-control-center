<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('container_scope_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->uuid('server_id');
            $table->timestamp('sampled_at', 6);
            $table->unsignedSmallInteger('scope_count');
            $table->timestamps(6);
            $table->unique(['server_id', 'sampled_at'], 'container_scope_snapshots_unique');
            $table->index(['server_id', 'sampled_at'], 'container_scope_snapshots_period');
            $table->foreign('server_id')->references('id')->on('telemetry_servers')->cascadeOnDelete();
        });

        Schema::create('container_scope_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('server_id');
            $table->char('event_key', 64);
            $table->char('container_id', 64);
            $table->string('event_type', 32);
            $table->timestamp('previous_sampled_at', 6)->nullable();
            $table->timestamp('observed_at', 6);
            $table->unsignedInteger('sample_gap_seconds')->nullable();
            $table->boolean('previous_scope_populated')->nullable();
            $table->boolean('scope_populated')->nullable();
            $table->timestamps(6);
            $table->unique(['server_id', 'event_key'], 'container_scope_events_unique');
            $table->index(['server_id', 'observed_at'], 'container_scope_events_period');
            $table->index(['server_id', 'container_id', 'observed_at'], 'container_scope_events_entity_period');
            $table->foreign('server_id')->references('id')->on('telemetry_servers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('container_scope_events');
        Schema::dropIfExists('container_scope_snapshots');
    }
};
