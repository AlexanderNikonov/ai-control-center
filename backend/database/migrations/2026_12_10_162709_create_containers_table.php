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
        Schema::create('containers', function (Blueprint $table) {
            $table->id();
            $table->string('container_id');
            $table->string('name');
            $table->string('image');
            $table->string('status');
            $table->string('ports')->nullable();
            $table->string('running_for');
            $table->unsignedInteger('cpu_percent')->nullable();
            $table->unsignedInteger('memory_usage')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('containers');
    }
};
