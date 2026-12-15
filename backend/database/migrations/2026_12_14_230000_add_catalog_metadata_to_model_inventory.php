<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('model_inventory', function (Blueprint $table): void {
            $table->unsignedInteger('context_length_catalog')->nullable()->after('context_configured');
            $table->unsignedInteger('native_context')->nullable()->after('context_length_catalog');
            $table->unsignedBigInteger('parameter_count')->nullable()->after('native_context');
            $table->unsignedBigInteger('model_size_bytes')->nullable()->after('parameter_count');
            $table->string('quantization', 48)->nullable()->after('model_size_bytes');
            $table->json('catalog_metadata')->nullable()->after('configuration');
        });
    }

    public function down(): void
    {
        Schema::table('model_inventory', function (Blueprint $table): void {
            $table->dropColumn([
                'context_length_catalog', 'native_context', 'parameter_count',
                'model_size_bytes', 'quantization', 'catalog_metadata',
            ]);
        });
    }
};
