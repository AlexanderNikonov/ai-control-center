<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('filesystem_samples', function (Blueprint $table): void {
            $table->id();
            $table->uuid('server_id');
            $table->string('mount_point', 255);
            $table->string('device_name', 255)->nullable();
            $table->string('filesystem_type', 32)->nullable();
            $table->timestamp('sampled_at', 6);
            $table->unsignedBigInteger('total_bytes')->nullable();
            $table->unsignedBigInteger('used_bytes')->nullable();
            $table->unsignedBigInteger('available_bytes')->nullable();
            $table->unsignedBigInteger('reserved_bytes')->nullable();
            $table->decimal('usage_percent', 6, 2)->nullable();
            $table->unsignedBigInteger('inodes_total')->nullable();
            $table->unsignedBigInteger('inodes_used')->nullable();
            $table->unsignedBigInteger('inodes_available')->nullable();
            $table->timestamps(6);
            $table->unique(['server_id', 'mount_point', 'sampled_at'], 'filesystem_mount_sample_unique');
            $table->index(['server_id', 'sampled_at']);
            $table->index(['server_id', 'mount_point', 'sampled_at'], 'filesystem_mount_period');
            $table->foreign('server_id')->references('id')->on('telemetry_servers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('filesystem_samples');
    }
};
