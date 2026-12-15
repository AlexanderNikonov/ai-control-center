<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TelemetryServerScopingTest extends TestCase
{
    use RefreshDatabase;

    public function test_host_scoped_telemetry_tables_carry_a_server_uuid(): void
    {
        $tables = [
            'gpu_inventory',
            'system_samples',
            'gpu_samples',
            'gpu_process_snapshots',
            'gpu_process_lifecycles',
            'network_samples',
            'disk_samples',
            'service_samples',
            'telemetry_collector_health',
            'telemetry_rollups',
            'cpu_core_samples',
            'model_inventory',
            'model_runtime_samples',
            'model_lifecycle_events',
            'filesystem_samples',
            'container_samples',
            'journal_events',
            'telemetry_journal_cursors',
            'alert_rule_states',
            'alert_incidents',
            'database_size_samples',
            'llm_requests',
            'directory_size_samples',
            'container_scope_snapshots',
            'container_scope_events',
        ];

        foreach ($tables as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'server_id'), "{$table} must be scoped by server_id");
        }
    }

    public function test_process_samples_inherit_server_scope_through_their_lifecycle(): void
    {
        $this->assertFalse(Schema::hasColumn('gpu_process_samples', 'server_id'));
        $this->assertTrue(Schema::hasColumn('gpu_process_samples', 'process_lifecycle_id'));
        $this->assertTrue(Schema::hasColumn('gpu_process_lifecycles', 'server_id'));
    }

    public function test_user_preferences_and_rule_definitions_are_not_telemetry_samples(): void
    {
        $this->assertFalse(Schema::hasColumn('user_preferences', 'server_id'));
        $this->assertFalse(Schema::hasColumn('alert_rules', 'server_id'));
    }
}
