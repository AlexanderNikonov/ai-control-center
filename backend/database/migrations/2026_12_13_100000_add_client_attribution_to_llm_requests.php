<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('llm_requests', function (Blueprint $table): void {
            $table->string('client_source_basis', 32)->default('unknown')->after('client_source');
            $table->index(['server_id', 'client_source', 'started_at'], 'llm_requests_client_period');
        });
    }

    public function down(): void
    {
        Schema::table('llm_requests', function (Blueprint $table): void {
            $table->dropIndex('llm_requests_client_period');
            $table->dropColumn('client_source_basis');
        });
    }
};
