<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('alert_incidents', function (Blueprint $table): void {
            $table->index(['server_id', 'first_seen_at'], 'alert_incident_export_range');
            $table->index(['server_id', 'entity_key', 'first_seen_at'], 'alert_incident_export_entity_range');
        });
    }

    public function down(): void
    {
        Schema::table('alert_incidents', function (Blueprint $table): void {
            $table->dropIndex('alert_incident_export_range');
            $table->dropIndex('alert_incident_export_entity_range');
        });
    }
};
