<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('llm_requests', function (Blueprint $table): void {
            $table->unsignedSmallInteger('llama_slot_id')->nullable()->after('model_id');
            $table->string('slot_assignment_basis', 48)->nullable()->after('llama_slot_id');
        });
    }

    public function down(): void
    {
        Schema::table('llm_requests', function (Blueprint $table): void {
            $table->dropColumn(['llama_slot_id', 'slot_assignment_basis']);
        });
    }
};
