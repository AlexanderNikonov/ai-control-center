<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('llm_requests', function (Blueprint $table): void {
            $table->unsignedInteger('prompt_tokens')->nullable();
            $table->unsignedInteger('completion_tokens')->nullable();
            $table->unsignedInteger('reasoning_tokens')->nullable();
            $table->unsignedInteger('cached_prompt_tokens')->nullable();
            $table->unsignedInteger('decode_window_ms')->nullable();
            $table->string('token_usage_source', 24)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('llm_requests', function (Blueprint $table): void {
            $table->dropColumn([
                'prompt_tokens', 'completion_tokens', 'reasoning_tokens',
                'cached_prompt_tokens', 'decode_window_ms', 'token_usage_source',
            ]);
        });
    }
};
