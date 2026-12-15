<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('journal_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('server_id');
            $table->char('event_key', 64);
            $table->timestamp('occurred_at', 6);
            $table->timestamp('observed_at', 6);
            $table->string('source_unit', 160);
            $table->unsignedTinyInteger('priority');
            $table->string('severity', 16);
            $table->string('event_code', 40);
            $table->char('message_id', 32)->nullable();
            $table->unsignedInteger('errno')->nullable();
            $table->string('journal_cursor', 512);
            $table->timestamps(6);
            $table->unique(['server_id', 'event_key'], 'journal_events_dedupe');
            $table->index(['server_id', 'occurred_at'], 'journal_events_period');
            $table->index(['server_id', 'source_unit', 'occurred_at'], 'journal_events_unit_period');
            $table->index(['server_id', 'severity', 'occurred_at'], 'journal_events_severity_period');
            $table->foreign('server_id')->references('id')->on('telemetry_servers')->cascadeOnDelete();
        });

        Schema::create('telemetry_journal_cursors', function (Blueprint $table): void {
            $table->id();
            $table->uuid('server_id');
            $table->string('source', 32);
            $table->string('cursor', 512);
            $table->timestamp('updated_at', 6);
            $table->unique(['server_id', 'source'], 'telemetry_journal_cursor_unique');
            $table->foreign('server_id')->references('id')->on('telemetry_servers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telemetry_journal_cursors');
        Schema::dropIfExists('journal_events');
    }
};
