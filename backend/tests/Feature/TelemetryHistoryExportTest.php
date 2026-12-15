<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TelemetryHistoryExportTest extends TestCase
{
    private string $serverId = '123e4567-e89b-12d3-a456-426614174211';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public function test_export_requires_authentication_and_rejects_unknown_sources(): void
    {
        $params = ['source' => 'gpu', 'from' => '2026-12-01T00:00:00Z', 'to' => '2026-12-02T00:00:00Z', 'format' => 'json'];
        $this->getJson('/api/telemetry/export?'.http_build_query($params))->assertUnauthorized();

        $this->actingAs($this->makeUser(), 'sanctum')
            ->getJson('/api/telemetry/export?'.http_build_query([...$params, 'source' => 'users']))
            ->assertUnprocessable();
    }

    public function test_incident_range_indexes_support_server_entity_and_start_time_filtering(): void
    {
        $indexes = collect(Schema::getIndexes('alert_incidents'))->pluck('name')->all();
        self::assertContains('alert_incident_export_range', $indexes);
        self::assertContains('alert_incident_export_entity_range', $indexes);
    }

    public function test_json_export_includes_raw_samples_and_rollups_without_claiming_rollups_are_raw(): void
    {
        $this->createServer();
        $uuid = 'GPU-TEST-1';
        DB::table('gpu_inventory')->insert([
            'server_id' => $this->serverId, 'gpu_uuid' => $uuid, 'gpu_index' => 0, 'name' => 'Test GPU',
            'first_seen_at' => '2026-12-01 00:00:00', 'last_seen_at' => '2026-12-03 00:00:00',
            'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
        ]);
        DB::table('gpu_samples')->insert([
            'server_id' => $this->serverId, 'gpu_uuid' => $uuid, 'sampled_at' => '2026-12-02 12:00:00',
            'temperature_c' => 42, 'gpu_utilization_percent' => 17,
            'created_at' => '2026-12-02 12:00:00', 'updated_at' => '2026-12-02 12:00:00',
        ]);
        DB::table('telemetry_rollups')->insert([
            'server_id' => $this->serverId, 'source' => 'gpu', 'entity_id' => $uuid,
            'bucket_seconds' => 60, 'bucket_at' => '2026-12-02 11:59:00', 'sample_count' => 12,
            'metrics' => json_encode([
                'temperature_c' => ['count' => 12, 'sum' => 480, 'min' => 40, 'max' => 45],
                'pstate:p8' => ['count' => 12, 'sum' => 12, 'min' => 1, 'max' => 1],
                'secret_future_metric' => ['count' => 12, 'sum' => 100],
            ]),
            'created_at' => '2026-12-02 12:00:00', 'updated_at' => '2026-12-02 12:00:00',
        ]);
        foreach (['2026-12-02 00:00:00', '2026-12-02 00:01:00'] as $bucketAt) {
            DB::table('telemetry_rollups')->insert([
                'server_id' => $this->serverId, 'source' => 'gpu', 'entity_id' => $uuid,
                'bucket_seconds' => 60, 'bucket_at' => $bucketAt, 'sample_count' => 1,
                'metrics' => '{}', 'created_at' => '2026-12-02 12:00:00', 'updated_at' => '2026-12-02 12:00:00',
            ]);
        }
        DB::table('telemetry_rollups')->insert([
            'server_id' => $this->serverId, 'source' => 'gpu', 'entity_id' => 'GPU-OTHER',
            'bucket_seconds' => 60, 'bucket_at' => '2026-12-02 11:59:00', 'sample_count' => 1,
            'metrics' => '{}', 'created_at' => '2026-12-02 12:00:00', 'updated_at' => '2026-12-02 12:00:00',
        ]);

        $this->actingAs($this->makeUser(), 'sanctum');
        $response = $this->get('/api/telemetry/export?'.http_build_query([
            'source' => 'gpu', 'entity' => $uuid, 'from' => '2026-12-02T00:00:30Z',
            'to' => '2026-12-03T00:00:00Z', 'format' => 'json',
        ]))->assertOk();

        $decoded = json_decode($response->streamedContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($this->serverId, $decoded['meta']['server_id']);
        self::assertCount(3, $decoded['data']);
        self::assertSame(['raw', 'rollup', 'rollup'], array_column($decoded['data'], 'aggregation'));
        self::assertSame([5, 60, 60], array_column($decoded['data'], 'resolution_seconds'));
        self::assertSame([$uuid, $uuid, $uuid], array_column($decoded['data'], 'entity_id'));
        self::assertSame(12, $decoded['data'][1]['sample_count']);
        self::assertArrayHasKey('pstate:p8', $decoded['data'][1]['values']);
        self::assertArrayNotHasKey('secret_future_metric', $decoded['data'][1]['values']);
        self::assertSame('2026-12-02T00:01:00+00:00', $decoded['data'][2]['sampled_at_utc']);
        self::assertStringNotContainsString('2026-12-02T00:00:00+00:00', json_encode($decoded['data'], JSON_THROW_ON_ERROR));
        self::assertTrue($decoded['meta']['partial_rollup_buckets_excluded']);
    }

    public function test_csv_export_escapes_formula_like_entity_and_sets_private_download_headers(): void
    {
        $this->createServer();
        DB::table('network_samples')->insert([
            'server_id' => $this->serverId, 'interface_name' => '=danger', 'sampled_at' => '2026-12-02 12:00:00',
            'rx_bytes_total' => 100, 'tx_bytes_total' => 200,
            'created_at' => '2026-12-02 12:00:00', 'updated_at' => '2026-12-02 12:00:00',
        ]);
        $this->actingAs($this->makeUser(), 'sanctum');
        $response = $this->get('/api/telemetry/export?'.http_build_query([
            'source' => 'network', 'from' => '2026-12-02T00:00:00Z', 'to' => '2026-12-03T00:00:00Z', 'format' => 'csv',
        ]))->assertOk();

        self::assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $csv = $response->streamedContent();
        self::assertStringContainsString("'=danger", $csv);
        self::assertStringContainsString('raw', $csv);
    }

    public function test_system_export_rejects_an_entity_filter(): void
    {
        $this->createServer();
        $this->actingAs($this->makeUser(), 'sanctum')
            ->get('/api/telemetry/export?'.http_build_query([
                'source' => 'system', 'entity' => 'arbitrary', 'from' => '2026-12-02T00:00:00Z',
                'to' => '2026-12-03T00:00:00Z', 'format' => 'json',
            ]))->assertUnprocessable();
    }

    public function test_directory_size_export_is_scoped_and_contains_only_allowlisted_metadata(): void
    {
        $this->createServer();
        foreach ([
            ['model_store', 8192, 'available', null],
            ['system_journal', null, 'unavailable', 'scan_timeout'],
        ] as [$scope, $size, $availability, $reason]) {
            DB::table('directory_size_samples')->insert([
                'server_id' => $this->serverId, 'scope' => $scope, 'sampled_at' => '2026-12-02 12:00:00',
                'size_bytes' => $size, 'availability' => $availability, 'reason_code' => $reason,
                'created_at' => '2026-12-02 12:00:00', 'updated_at' => '2026-12-02 12:00:00',
            ]);
        }

        $this->actingAs($this->makeUser(), 'sanctum');
        $response = $this->get('/api/telemetry/export?'.http_build_query([
            'source' => 'directory_size', 'entity' => 'model_store', 'from' => '2026-12-02T00:00:00Z',
            'to' => '2026-12-03T00:00:00Z', 'format' => 'json',
        ]))->assertOk();
        $decoded = json_decode($response->streamedContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(1, $decoded['data']);
        self::assertSame('model_store', $decoded['data'][0]['entity_id']);
        self::assertSame(8192, $decoded['data'][0]['values']['size_bytes']);
        self::assertSame('available', $decoded['data'][0]['values']['availability']);
        self::assertArrayNotHasKey('path', $decoded['data'][0]['values']);
    }

    public function test_system_export_whitelists_raw_and_rollup_fields(): void
    {
        $this->createServer();
        Schema::table('system_samples', function ($table): void {
            $table->text('future_secret_field')->nullable();
        });
        DB::table('system_samples')->insert([
            'server_id' => $this->serverId, 'sampled_at' => '2026-12-02 12:00:00',
            'cpu_usage_percent' => 42, 'future_secret_field' => 'raw-private-payload',
            'created_at' => '2026-12-02 12:00:00', 'updated_at' => '2026-12-02 12:00:00',
        ]);
        DB::table('telemetry_rollups')->insert([
            'server_id' => $this->serverId, 'source' => 'system', 'entity_id' => 'host',
            'bucket_seconds' => 60, 'bucket_at' => '2026-12-02 12:00:00', 'sample_count' => 12,
            'metrics' => json_encode([
                'cpu_usage_percent' => ['count' => 12, 'min' => 20, 'max' => 60, 'sum' => 480, 'future_secret' => 'nested-private-payload'],
                'future_secret_metric' => ['count' => 12, 'sum' => 120],
            ], JSON_THROW_ON_ERROR),
            'created_at' => '2026-12-02 12:00:00', 'updated_at' => '2026-12-02 12:00:00',
        ]);

        $this->actingAs($this->makeUser(), 'sanctum');
        $response = $this->get('/api/telemetry/export?'.http_build_query([
            'source' => 'system', 'from' => '2026-12-02T00:00:00Z', 'to' => '2026-12-03T00:00:00Z', 'format' => 'json',
        ]))->assertOk();
        $payload = $response->streamedContent();
        $decoded = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(42, (int) $decoded['data'][0]['values']['cpu_usage_percent']);
        self::assertArrayNotHasKey('future_secret_field', $decoded['data'][0]['values']);
        $rollup = collect($decoded['data'])->firstWhere('aggregation', 'rollup');
        self::assertNotNull($rollup);
        self::assertArrayHasKey('cpu_usage_percent', $rollup['values']);
        self::assertArrayNotHasKey('future_secret_metric', $rollup['values']);
        self::assertArrayNotHasKey('future_secret', $rollup['values']['cpu_usage_percent']);
        self::assertStringNotContainsString('private-payload', $payload);
    }

    public function test_gpu_process_export_includes_safe_lifecycle_fields_but_no_command_arguments(): void
    {
        $this->createServer();
        $uuid = 'GPU-PROCESS-1';
        DB::table('gpu_inventory')->insert([
            'server_id' => $this->serverId, 'gpu_uuid' => $uuid, 'gpu_index' => 0, 'name' => 'Test GPU',
            'first_seen_at' => '2026-12-01 00:00:00', 'last_seen_at' => '2026-12-03 00:00:00',
            'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
        ]);
        $lifecycleId = DB::table('gpu_process_lifecycles')->insertGetId([
            'server_id' => $this->serverId, 'process_key' => str_repeat('a', 64), 'gpu_uuid' => $uuid,
            'pid' => 1234, 'boot_id' => str_repeat('b', 32), 'identity_confident' => true,
            'process_name' => 'llama-server', 'service_unit' => 'ai-llama-server.service',
            'model_id' => 'qwen-test', 'workload_type' => 'llm', 'first_seen_at' => '2026-12-02 12:00:00',
            'last_seen_at' => '2026-12-02 12:00:10', 'peak_vram_bytes' => 4096,
            'created_at' => '2026-12-02 12:00:00', 'updated_at' => '2026-12-02 12:00:00',
        ]);
        DB::table('gpu_process_samples')->insert([
            'process_lifecycle_id' => $lifecycleId, 'sampled_at' => '2026-12-02 12:00:10',
            'model_id' => 'qwen-test', 'used_vram_bytes' => 2048, 'gpu_utilization_percent' => 42,
            'created_at' => '2026-12-02 12:00:10', 'updated_at' => '2026-12-02 12:00:10',
        ]);

        $this->actingAs($this->makeUser(), 'sanctum');
        $response = $this->get('/api/telemetry/export?'.http_build_query([
            'source' => 'gpu_process', 'entity' => $uuid, 'from' => '2026-12-02T00:00:00Z',
            'to' => '2026-12-03T00:00:00Z', 'format' => 'json',
        ]))->assertOk();
        $decoded = json_decode($response->streamedContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(1, $decoded['data']);
        self::assertSame($uuid, $decoded['data'][0]['entity_id']);
        self::assertSame('raw', $decoded['data'][0]['aggregation']);
        self::assertSame('llama-server', $decoded['data'][0]['values']['process_name']);
        self::assertSame(2048, $decoded['data'][0]['values']['used_vram_bytes']);
        self::assertArrayNotHasKey('command_line', $decoded['data'][0]['values']);
        self::assertArrayNotHasKey('cmdline', $decoded['data'][0]['values']);
    }

    public function test_model_event_export_is_entity_scoped_and_preserves_observed_event_metadata(): void
    {
        $this->createServer();
        foreach (['qwen-test', 'other-model'] as $modelId) {
            DB::table('model_inventory')->insert([
                'server_id' => $this->serverId, 'model_id' => $modelId, 'display_name' => $modelId,
                'status' => 'loaded', 'first_seen_at' => '2026-12-02 12:00:00', 'last_seen_at' => '2026-12-02 12:00:00',
                'created_at' => '2026-12-02 12:00:00', 'updated_at' => '2026-12-02 12:00:00',
            ]);
        }
        foreach ([['qwen-test', 'loading', 'loaded'], ['other-model', 'unloaded', 'loaded']] as [$modelId, $from, $to]) {
            DB::table('model_lifecycle_events')->insert([
                'server_id' => $this->serverId, 'model_id' => $modelId,
                'event_key' => hash('sha256', $modelId), 'event_type' => 'status_changed',
                'from_status' => $from, 'to_status' => $to, 'observed_at' => '2026-12-02 12:00:10',
                'source' => 'llama-router', 'created_at' => '2026-12-02 12:00:10', 'updated_at' => '2026-12-02 12:00:10',
            ]);
        }

        $this->actingAs($this->makeUser(), 'sanctum');
        $response = $this->get('/api/telemetry/export?'.http_build_query([
            'source' => 'model_events', 'entity' => 'qwen-test', 'from' => '2026-12-02T00:00:00Z',
            'to' => '2026-12-03T00:00:00Z', 'format' => 'json',
        ]))->assertOk();
        $decoded = json_decode($response->streamedContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(1, $decoded['data']);
        self::assertSame('event_rows; use sampled_at_utc for time ordering', $decoded['meta']['ordering']);
        self::assertFalse($decoded['meta']['rollups_available']);
        self::assertNull($decoded['meta']['overlap_note']);
        self::assertSame('qwen-test', $decoded['data'][0]['entity_id']);
        self::assertSame('event', $decoded['data'][0]['aggregation']);
        self::assertNull($decoded['data'][0]['resolution_seconds']);
        self::assertSame('loading', $decoded['data'][0]['values']['from_status']);
        self::assertSame('loaded', $decoded['data'][0]['values']['to_status']);
        self::assertSame('llama-router', $decoded['data'][0]['values']['source']);
    }

    public function test_incident_export_is_bounded_to_safe_fields_and_never_exports_comments_or_user_identity(): void
    {
        $this->createServer();
        $ruleId = DB::table('alert_rules')->where('rule_key', 'gpu_temperature')->value('id');
        self::assertNotNull($ruleId);
        $admin = $this->makeUser();
        DB::table('alert_incidents')->insert([
            'server_id' => $this->serverId, 'alert_rule_id' => $ruleId, 'fingerprint' => str_repeat('c', 64),
            'entity_key' => 'GPU-TEST-1', 'severity' => 'critical', 'status' => 'recovered',
            'observed_value' => 82, 'threshold_value' => 80, 'source_state' => 'ready',
            'first_seen_at' => '2026-12-02 12:00:10', 'last_seen_at' => '2026-12-02 12:01:10',
            'recovered_at' => '2026-12-02 12:01:20', 'acknowledged_at' => '2026-12-02 12:00:20', 'acknowledged_by' => $admin->id,
            'acknowledgement_comment' => 'private administrator note',
            'created_at' => '2026-12-02 12:00:10', 'updated_at' => '2026-12-02 12:01:20',
        ]);
        DB::table('alert_incidents')->insert([
            'server_id' => $this->serverId, 'alert_rule_id' => $ruleId, 'fingerprint' => str_repeat('d', 64),
            'entity_key' => 'GPU-TEST-1', 'severity' => 'warning', 'status' => 'recovered',
            'observed_value' => 76, 'threshold_value' => 75, 'source_state' => 'ready',
            'first_seen_at' => '2026-12-01 23:59:00', 'last_seen_at' => '2026-12-02 00:01:00',
            'recovered_at' => '2026-12-02 00:02:00',
            'created_at' => '2026-12-01 23:59:00', 'updated_at' => '2026-12-02 00:02:00',
        ]);
        DB::table('alert_incidents')->insert([
            'server_id' => $this->serverId, 'alert_rule_id' => $ruleId, 'fingerprint' => str_repeat('e', 64),
            'entity_key' => 'GPU-OTHER', 'severity' => 'warning', 'status' => 'recovered',
            'observed_value' => 77, 'threshold_value' => 75, 'source_state' => 'ready',
            'first_seen_at' => '2026-12-02 00:00:10', 'last_seen_at' => '2026-12-02 00:01:00',
            'recovered_at' => '2026-12-02 00:02:00',
            'created_at' => '2026-12-02 00:00:10', 'updated_at' => '2026-12-02 00:02:00',
        ]);
        $this->actingAs($admin, 'sanctum');
        $response = $this->get('/api/telemetry/export?'.http_build_query([
            'source' => 'incidents', 'entity' => 'GPU-TEST-1', 'from' => '2026-12-02T00:00:00Z',
            'to' => '2026-12-03T00:00:00Z', 'format' => 'json',
        ]))->assertOk();
        $decoded = json_decode($response->streamedContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(2, $decoded['data']);
        self::assertSame('event', $decoded['data'][0]['aggregation']);
        self::assertFalse($decoded['meta']['rollups_available']);
        self::assertNull($decoded['meta']['overlap_note']);
        self::assertStringContainsString('может быть раньше начала диапазона', $decoded['meta']['range_semantics']);
        self::assertSame('gpu_temperature', $decoded['data'][0]['values']['rule_key']);
        self::assertSame('critical', $decoded['data'][0]['values']['severity']);
        self::assertEquals(82.0, $decoded['data'][0]['values']['observed_value']);
        self::assertSame('Температура GPU', $decoded['data'][0]['values']['rule_name']);
        self::assertSame('2026-12-02T12:00:20+00:00', $decoded['data'][0]['values']['acknowledged_at_utc']);
        self::assertSame('2026-12-02T12:01:20+00:00', $decoded['data'][0]['values']['recovered_at_utc']);
        self::assertSame('2026-12-01T23:59:00+00:00', $decoded['data'][1]['sampled_at_utc']);
        $serialized = json_encode($decoded, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('private administrator note', $serialized);
        self::assertStringNotContainsString('acknowledged_by', $serialized);
        self::assertStringNotContainsString('fingerprint', $serialized);
    }

    private function createServer(): void
    {
        $now = CarbonImmutable::parse('2026-12-02 12:00:00', 'UTC');
        DB::table('telemetry_servers')->insert([
            'id' => $this->serverId, 'hostname' => 'export-test', 'first_seen_at' => $now,
            'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function makeUser(): User
    {
        static $counter = 0;
        $counter++;

        return User::create(['name' => 'Exporter', 'email' => "exporter{$counter}@example.test", 'password' => 'password']);
    }
}
