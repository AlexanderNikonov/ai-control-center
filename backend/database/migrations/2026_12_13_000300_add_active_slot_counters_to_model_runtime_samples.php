<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('model_runtime_samples', function (Blueprint $table): void {
            $table->unsignedBigInteger('active_prompt_tokens')->nullable();
            $table->unsignedBigInteger('active_prompt_tokens_processed')->nullable();
            $table->unsignedBigInteger('active_prompt_tokens_cached')->nullable();
            $table->unsignedBigInteger('active_decode_tokens')->nullable();
            $table->unsignedBigInteger('active_output_budget_tokens')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('model_runtime_samples', function (Blueprint $table): void {
            $table->dropColumn([
                'active_prompt_tokens', 'active_prompt_tokens_processed', 'active_prompt_tokens_cached',
                'active_decode_tokens', 'active_output_budget_tokens',
            ]);
        });
    }
};
