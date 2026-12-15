<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('directory_size_samples', function (Blueprint $table): void {
            $table->id();
            $table->uuid('server_id');
            $table->string('scope', 32);
            $table->timestamp('sampled_at', 6);
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->string('availability', 16);
            $table->string('reason_code', 32)->nullable();
            $table->timestamps(6);
            $table->unique(['server_id', 'scope', 'sampled_at'], 'directory_size_sample_unique');
            $table->index(['server_id', 'sampled_at'], 'directory_size_server_period');
            $table->foreign('server_id')->references('id')->on('telemetry_servers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('directory_size_samples');
    }
};
