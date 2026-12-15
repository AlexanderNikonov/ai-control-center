<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gpu_process_samples', function (Blueprint $table): void {
            $table->string('model_id', 191)->nullable()->after('sampled_at');
            $table->index(['model_id', 'sampled_at'], 'gpu_process_sample_model_time');
        });
    }

    public function down(): void
    {
        Schema::table('gpu_process_samples', function (Blueprint $table): void {
            $table->dropIndex('gpu_process_sample_model_time');
            $table->dropColumn('model_id');
        });
    }
};
