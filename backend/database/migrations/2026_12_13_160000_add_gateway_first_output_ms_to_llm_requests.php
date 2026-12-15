<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('llm_requests', function (Blueprint $table): void {
            $table->unsignedInteger('gateway_first_output_ms')->nullable()->after('backend_first_output_ms');
        });
    }

    public function down(): void
    {
        Schema::table('llm_requests', function (Blueprint $table): void {
            $table->dropColumn('gateway_first_output_ms');
        });
    }
};
