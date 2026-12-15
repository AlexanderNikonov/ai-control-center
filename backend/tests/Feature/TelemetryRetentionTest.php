<?php

namespace Tests\Feature;

use App\Console\Commands\CollectTelemetryCommand;
use App\Http\Controllers\TelemetryController;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TelemetryRetentionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public function test_it_creates_truthful_minute_rollups_and_keeps_raw_samples(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174000';
        $bucket = CarbonImmutable::now('UTC')->subMinutes(10)->startOfMinute();
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $bucket,
            'last_seen_at' => CarbonImmutable::now('UTC'), 'created_at' => $bucket, 'updated_at' => $bucket,
        ]);
        foreach ([10.0, 30.0] as $index => $cpu) {
            $at = $bucket->addSeconds(5 + (5 * $index))->format('Y-m-d H:i:s.u');
            DB::table('system_samples')->insert([
                'server_id' => $serverId, 'sampled_at' => $at, 'cpu_usage_percent' => $cpu,
                'cpu_user_percent' => $cpu / 2, 'cpu_system_percent' => 2,
                'swap_in_bytes_total' => 1000 + (1000 * $index),
                'swap_out_bytes_total' => 3000 + (2000 * $index), 'oom_kill_total' => 4 + $index,
                'ai_disk_free_bytes' => 50_000_000_000, 'created_at' => $at, 'updated_at' => $at,
            ]);
        }
        $fresh = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
        DB::table('system_samples')->insert([
            'server_id' => $serverId, 'sampled_at' => $fresh, 'ai_disk_free_bytes' => 50_000_000_000,
            'created_at' => $fresh, 'updated_at' => $fresh,
        ]);

        $exit = Artisan::call('telemetry:aggregate');
        self::assertSame(0, $exit, Artisan::output());
        $rollup = DB::table('telemetry_rollups')->where('source', 'system')->where('bucket_seconds', 60)->first();
        self::assertNotNull($rollup);
        self::assertSame(2, (int) $rollup->sample_count);
        $metrics = json_decode((string) $rollup->metrics, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(10.0, $metrics['cpu_usage_percent']['min']);
        self::assertSame(30.0, $metrics['cpu_usage_percent']['max']);
        self::assertSame(40.0, $metrics['cpu_usage_percent']['sum']);
        self::assertSame(3, DB::table('system_samples')->count());
        self::assertSame(20.0, $metrics['cpu_user_percent']['sum']);
        self::assertSame(1000.0, $metrics['swap_in_bytes_total']['delta']);
        self::assertSame(2000.0, $metrics['swap_out_bytes_total']['delta']);
        self::assertEquals(1.0, $metrics['oom_kill_total']['delta']);
    }

    public function test_aggregation_pauses_when_disk_sample_is_missing_or_stale(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174098';
        $now = CarbonImmutable::now('UTC');
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'disk-guard-test-host', 'first_seen_at' => $now->subMinutes(10),
            'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $staleAt = $now->subSeconds(61)->format('Y-m-d H:i:s.u');
        DB::table('system_samples')->insert([
            'server_id' => $serverId, 'sampled_at' => $staleAt, 'ai_disk_free_bytes' => 50_000_000_000,
            'created_at' => $staleAt, 'updated_at' => $staleAt,
        ]);

        self::assertSame(1, Artisan::call('telemetry:aggregate'));
        self::assertStringContainsString('fresh disk-space sample is required', Artisan::output());
        self::assertSame(0, DB::table('telemetry_rollups')->count());

        DB::table('system_samples')->where('server_id', $serverId)->update([
            'sampled_at' => CarbonImmutable::now('UTC')->addSeconds(10)->format('Y-m-d H:i:s.u'),
            'ai_disk_free_bytes' => 50_000_000_000,
        ]);
        self::assertSame(1, Artisan::call('telemetry:aggregate'));
        self::assertStringContainsString('fresh disk-space sample is required', Artisan::output());
        self::assertSame(0, DB::table('telemetry_rollups')->count());

        DB::table('system_samples')->where('server_id', $serverId)->update([
            'sampled_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
            'ai_disk_free_bytes' => null,
        ]);
        self::assertSame(1, Artisan::call('telemetry:aggregate'));
        self::assertStringContainsString('fresh disk-space sample is required', Artisan::output());
        self::assertSame(0, DB::table('telemetry_rollups')->count());
    }

    public function test_aggregation_pauses_below_the_required_disk_free_space_floor(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174097';
        $now = CarbonImmutable::now('UTC');
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'disk-floor-test-host', 'first_seen_at' => $now->subMinutes(10),
            'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $at = $now->format('Y-m-d H:i:s.u');
        DB::table('system_samples')->insert([
            'server_id' => $serverId, 'sampled_at' => $at, 'ai_disk_free_bytes' => 30_000_000_000,
            'created_at' => $at, 'updated_at' => $at,
        ]);

        self::assertSame(1, Artisan::call('telemetry:aggregate'));
        self::assertStringContainsString('below the configured safety floor', Artisan::output());
        self::assertSame(0, DB::table('telemetry_rollups')->count());
    }

    public function test_disk_rollups_preserve_read_write_service_time_and_operation_deltas(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174000';
        $bucket = CarbonImmutable::now('UTC')->subMinutes(10)->startOfMinute();
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $bucket,
            'last_seen_at' => CarbonImmutable::now('UTC'), 'created_at' => $bucket, 'updated_at' => $bucket,
        ]);
        foreach ([
            [$bucket->addSeconds(5), 100, 500, 200, 800],
            [$bucket->addSeconds(10), 120, 560, 220, 900],
        ] as [$time, $reads, $readTime, $writes, $writeTime]) {
            $at = $time->format('Y-m-d H:i:s.u');
            DB::table('disk_samples')->insert([
                'server_id' => $serverId, 'device_name' => 'nvme0n1', 'sampled_at' => $at,
                'read_operations_total' => $reads, 'read_time_ms_total' => $readTime,
                'write_operations_total' => $writes, 'write_time_ms_total' => $writeTime,
                'created_at' => $at, 'updated_at' => $at,
            ]);
        }
        $fresh = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
        DB::table('system_samples')->insert([
            'server_id' => $serverId, 'sampled_at' => $fresh, 'ai_disk_free_bytes' => 50_000_000_000,
            'created_at' => $fresh, 'updated_at' => $fresh,
        ]);

        self::assertSame(0, Artisan::call('telemetry:aggregate'));
        $rollup = DB::table('telemetry_rollups')->where('source', 'disk')->where('bucket_seconds', 60)->first();
        self::assertNotNull($rollup);
        $metrics = json_decode((string) $rollup->metrics, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(20.0, $metrics['read_operations_total']['delta']);
        self::assertSame(60.0, $metrics['read_time_ms_total']['delta']);
        self::assertSame(20.0, $metrics['write_operations_total']['delta']);
        self::assertSame(100.0, $metrics['write_time_ms_total']['delta']);
    }

    public function test_container_rollups_preserve_network_counter_deltas(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174096';
        $containerId = str_repeat('d', 64);
        $bucket = CarbonImmutable::now('UTC')->subMinutes(10)->startOfMinute();
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'container-network-rollup-test', 'first_seen_at' => $bucket,
            'last_seen_at' => CarbonImmutable::now('UTC'), 'created_at' => $bucket, 'updated_at' => $bucket,
        ]);
        foreach ([
            [$bucket->addSeconds(5), 100, 500],
            [$bucket->addSeconds(10), 900, 1700],
        ] as [$time, $rx, $tx]) {
            $at = $time->format('Y-m-d H:i:s.u');
            DB::table('container_samples')->insert([
                'server_id' => $serverId, 'container_id' => $containerId, 'sampled_at' => $at,
                'scope_populated' => true, 'docker_metadata_available' => true, 'docker_state' => 'running',
                'network_rx_bytes_total' => $rx, 'network_tx_bytes_total' => $tx,
                'created_at' => $at, 'updated_at' => $at,
            ]);
        }
        $fresh = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
        DB::table('system_samples')->insert([
            'server_id' => $serverId, 'sampled_at' => $fresh, 'ai_disk_free_bytes' => 50_000_000_000,
            'created_at' => $fresh, 'updated_at' => $fresh,
        ]);

        self::assertSame(0, Artisan::call('telemetry:aggregate'));
        $rollup = DB::table('telemetry_rollups')->where('server_id', $serverId)->where('source', 'container')
            ->where('entity_id', $containerId)->where('bucket_seconds', 60)->first();
        self::assertNotNull($rollup);
        $metrics = json_decode((string) $rollup->metrics, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(800.0, $metrics['network_rx_bytes_total']['delta']);
        self::assertSame(1200.0, $metrics['network_tx_bytes_total']['delta']);
    }

    public function test_retention_deletes_only_expired_telemetry_rows_in_bounded_batches(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174000';
        $old = CarbonImmutable::now('UTC')->subDays(9)->format('Y-m-d H:i:s.u');
        $current = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $old,
            'last_seen_at' => $current, 'created_at' => $old, 'updated_at' => $current,
        ]);
        foreach ([$old, $current] as $at) {
            DB::table('system_samples')->insert([
                'server_id' => $serverId, 'sampled_at' => $at, 'cpu_usage_percent' => 1,
                'created_at' => $at, 'updated_at' => $at,
            ]);
            DB::table('container_scope_snapshots')->insert([
                'server_id' => $serverId, 'sampled_at' => $at, 'scope_count' => 0,
                'created_at' => $at, 'updated_at' => $at,
            ]);
            DB::table('container_scope_events')->insert([
                'server_id' => $serverId, 'event_key' => hash('sha256', $at),
                'container_id' => str_repeat('a', 64), 'event_type' => 'appeared_in_cgroup',
                'previous_sampled_at' => $at, 'observed_at' => $at, 'sample_gap_seconds' => 15,
                'previous_scope_populated' => null, 'scope_populated' => 1,
                'created_at' => $at, 'updated_at' => $at,
            ]);
        }
        DB::table('logs')->insert(['level' => 'info', 'module' => 'test', 'message' => 'keep', 'created_at' => $old, 'updated_at' => $old]);

        self::assertSame(0, Artisan::call('telemetry:prune'));
        self::assertSame(1, DB::table('system_samples')->count());
        self::assertSame(1, DB::table('container_scope_snapshots')->count());
        self::assertSame(1, DB::table('container_scope_events')->count());
        self::assertSame(1, DB::table('logs')->count());
    }

    public function test_retention_once_removes_only_one_configured_batch_per_table(): void
    {
        config(['telemetry.delete_batch_rows' => 100]);
        $serverId = '123e4567-e89b-12d3-a456-426614174099';
        $old = CarbonImmutable::now('UTC')->subDays(9);
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'batch-test-host', 'first_seen_at' => $old,
            'last_seen_at' => CarbonImmutable::now('UTC'), 'created_at' => $old, 'updated_at' => CarbonImmutable::now('UTC'),
        ]);
        $rows = [];
        for ($index = 0; $index < 101; $index++) {
            $at = $old->addMicroseconds($index)->format('Y-m-d H:i:s.u');
            $rows[] = [
                'server_id' => $serverId, 'sampled_at' => $at, 'cpu_usage_percent' => 1,
                'created_at' => $at, 'updated_at' => $at,
            ];
        }
        DB::table('system_samples')->insert($rows);

        self::assertSame(0, Artisan::call('telemetry:prune', ['--once' => true]));
        self::assertSame(1, DB::table('system_samples')->count(), 'A single --once run must not exceed the configured 100-row batch.');
        self::assertSame(0, Artisan::call('telemetry:prune', ['--once' => true]));
        self::assertSame(0, DB::table('system_samples')->count(), 'The next scheduled batch should finish deleting the expired rows.');
    }

    public function test_retention_prunes_only_recovered_alerts_past_the_configured_window(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174000';
        $now = CarbonImmutable::now('UTC');
        $old = $now->subDays(366);
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $old,
            'last_seen_at' => $now, 'created_at' => $old, 'updated_at' => $now,
        ]);
        $ruleId = DB::table('alert_rules')->value('id');
        self::assertNotNull($ruleId);

        foreach ([
            ['fingerprint' => str_repeat('a', 64), 'status' => 'recovered', 'recovered_at' => $old],
            ['fingerprint' => str_repeat('b', 64), 'status' => 'active', 'recovered_at' => null],
            ['fingerprint' => str_repeat('c', 64), 'status' => 'recovered', 'recovered_at' => $now],
        ] as $incident) {
            DB::table('alert_incidents')->insert([
                'server_id' => $serverId, 'alert_rule_id' => $ruleId,
                'fingerprint' => $incident['fingerprint'], 'severity' => 'warning',
                'status' => $incident['status'], 'first_seen_at' => $old,
                'last_seen_at' => $incident['recovered_at'] ?? $now,
                'recovered_at' => $incident['recovered_at'],
                'created_at' => $old, 'updated_at' => $now,
            ]);
        }

        self::assertSame(0, Artisan::call('telemetry:prune'));
        self::assertSame(2, DB::table('alert_incidents')->count());
        self::assertDatabaseHas('alert_incidents', ['fingerprint' => str_repeat('b', 64), 'status' => 'active']);
        self::assertDatabaseHas('alert_incidents', ['fingerprint' => str_repeat('c', 64), 'status' => 'recovered']);
    }

    public function test_saved_retention_policy_is_used_by_the_bounded_pruner(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174000';
        $now = CarbonImmutable::now('UTC');
        $old = $now->subDays(20)->format('Y-m-d H:i:s.u');
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $old,
            'last_seen_at' => $now, 'created_at' => $old, 'updated_at' => $now,
        ]);
        DB::table('system_samples')->insert([
            'server_id' => $serverId, 'sampled_at' => $old, 'cpu_usage_percent' => 1,
            'created_at' => $old, 'updated_at' => $old,
        ]);
        DB::table('settings')->insert([
            'key' => 'telemetry_retention_policy',
            'value' => json_encode(['raw_days' => 30], JSON_THROW_ON_ERROR),
            'created_at' => $now, 'updated_at' => $now,
        ]);

        self::assertSame(0, Artisan::call('telemetry:prune'));
        self::assertSame(1, DB::table('system_samples')->count());
    }

    public function test_saved_request_retention_prunes_only_expired_llm_history(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174035';
        $now = CarbonImmutable::now('UTC');
        $old = $now->subDays(91);
        $recent = $now->subDays(89);
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $old,
            'last_seen_at' => $now, 'created_at' => $old, 'updated_at' => $now,
        ]);
        foreach ([
            ['request_id' => '423e4567-e89b-12d3-a456-426614174035', 'at' => $old],
            ['request_id' => '523e4567-e89b-12d3-a456-426614174035', 'at' => $recent],
        ] as $request) {
            DB::table('llm_requests')->insert([
                'server_id' => $serverId, 'request_id' => $request['request_id'],
                'model_id' => 'retention-test', 'endpoint' => 'responses', 'client_source' => 'unknown',
                'status' => 'completed', 'started_at' => $request['at'], 'finished_at' => $request['at'],
                'http_status' => 200, 'backend_first_output_ms' => 100, 'duration_ms' => 200,
                'created_at' => $request['at'], 'updated_at' => $request['at'],
            ]);
        }
        DB::table('settings')->insert([
            'key' => 'telemetry_retention_policy',
            'value' => json_encode(['request_days' => 90], JSON_THROW_ON_ERROR),
            'created_at' => $now, 'updated_at' => $now,
        ]);

        self::assertSame(0, Artisan::call('telemetry:prune'));
        self::assertSame(1, DB::table('llm_requests')->count());
        self::assertDatabaseHas('llm_requests', ['request_id' => '523e4567-e89b-12d3-a456-426614174035']);
    }

    public function test_wide_history_ranges_read_rollups_and_expose_real_extrema(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174000';
        $now = CarbonImmutable::now('UTC');
        $bucket = $now->subHours(10)->startOfMinute();
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $bucket,
            'last_seen_at' => $now, 'created_at' => $bucket, 'updated_at' => $now,
        ]);
        DB::table('telemetry_rollups')->insert([
            'server_id' => $serverId, 'source' => 'system', 'entity_id' => 'host', 'bucket_seconds' => 900,
            'bucket_at' => $bucket->format('Y-m-d H:i:s'), 'sample_count' => 120,
            'metrics' => json_encode(['cpu_usage_percent' => ['count' => 120, 'min' => 10.0, 'max' => 70.0, 'sum' => 3600.0]]),
            'created_at' => $now, 'updated_at' => $now,
        ]);

        $request = Request::create('/api/telemetry/system/history', 'GET', [
            'from' => $now->subHours(12)->toIso8601String(), 'to' => $now->toIso8601String(), 'limit' => 100,
        ]);
        $response = (new TelemetryController)->systemHistory($request)->getData(true);

        self::assertSame('rollup', $response['meta']['aggregation']);
        self::assertSame(900, $response['meta']['resolution_seconds']);
        self::assertEquals(30.0, $response['data'][0]['cpu_usage_percent']);
        self::assertEquals(10.0, $response['data'][0]['cpu_usage_percent_min']);
        self::assertEquals(70.0, $response['data'][0]['cpu_usage_percent_max']);
    }

    public function test_all_gpu_history_includes_total_vram_for_measured_capacity_ratio(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174000';
        $gpuUuid = 'GPU-test-request-timeline';
        $now = CarbonImmutable::now('UTC');
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $now,
            'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('gpu_inventory')->insert([
            'server_id' => $serverId, 'gpu_uuid' => $gpuUuid, 'name' => 'Test GPU',
            'first_seen_at' => $now, 'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('gpu_samples')->insert([
            'server_id' => $serverId, 'gpu_uuid' => $gpuUuid, 'sampled_at' => $now,
            'temperature_c' => 42, 'gpu_utilization_percent' => 25,
            'memory_total_bytes' => 8_000_000_000, 'memory_used_bytes' => 4_000_000_000,
            'power_usage_watts' => 60, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $response = (new TelemetryController)->allGpuHistory(Request::create('/api/telemetry/gpus/history', 'GET', [
            'from' => $now->subMinute()->toIso8601String(), 'to' => $now->addMinute()->toIso8601String(), 'limit' => 1000,
        ]))->getData(true);

        self::assertTrue($response['success']);
        self::assertSame($gpuUuid, $response['data'][0]['gpu_uuid']);
        self::assertSame(8_000_000_000, (int) $response['data'][0]['memory_total_bytes']);
        self::assertSame(4_000_000_000, (int) $response['data'][0]['memory_used_bytes']);
    }

    public function test_cpu_core_and_network_history_read_real_entity_rollups(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174000';
        $now = CarbonImmutable::now('UTC');
        $bucket = $now->subHours(10)->startOfMinute();
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $bucket,
            'last_seen_at' => $now, 'created_at' => $bucket, 'updated_at' => $now,
        ]);
        DB::table('telemetry_rollups')->insert([
            [
                'server_id' => $serverId, 'source' => 'cpu_core', 'entity_id' => '3', 'bucket_seconds' => 900,
                'bucket_at' => $bucket->format('Y-m-d H:i:s'), 'sample_count' => 12,
                'metrics' => json_encode([
                    'usage_percent' => ['count' => 12, 'min' => 10.0, 'max' => 50.0, 'sum' => 240.0],
                    'frequency_mhz' => ['count' => 12, 'min' => 800.0, 'max' => 3600.0, 'sum' => 26400.0],
                    'temperature_c' => ['count' => 12, 'min' => 38.0, 'max' => 54.0, 'sum' => 552.0],
                ]),
                'created_at' => $now, 'updated_at' => $now,
            ],
            [
                'server_id' => $serverId, 'source' => 'network', 'entity_id' => 'enp5s0', 'bucket_seconds' => 900,
                'bucket_at' => $bucket->format('Y-m-d H:i:s'), 'sample_count' => 12,
                'metrics' => json_encode(['rx_bytes_total' => ['count' => 12, 'first' => 1000, 'last' => 7000, 'delta' => 6000, 'resets' => 0]]),
                'created_at' => $now, 'updated_at' => $now,
            ],
        ]);

        $params = ['from' => $now->subHours(12)->toIso8601String(), 'to' => $now->toIso8601String(), 'limit' => 100];
        $core = (new TelemetryController)->cpuCoreHistory(Request::create('/api/telemetry/cpu-cores/history', 'GET', $params))->getData(true);
        $network = (new TelemetryController)->networkHistory(Request::create('/api/telemetry/network/history', 'GET', $params))->getData(true);

        self::assertSame(3, (int) $core['data'][0]['core_index']);
        self::assertEquals(20.0, $core['data'][0]['usage_percent']);
        self::assertEquals(2200.0, $core['data'][0]['frequency_mhz']);
        self::assertEquals(46.0, $core['data'][0]['temperature_c']);
        self::assertSame('enp5s0', $network['data'][0]['interface_name']);
        self::assertEquals(6000.0, $network['data'][0]['rx_bytes_total_delta']);
        self::assertSame(0, $network['data'][0]['rx_bytes_total_counter_resets']);
    }

    public function test_system_history_returns_cpu_breakdown_and_vm_counters(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174000';
        $now = CarbonImmutable::now('UTC');
        $at = $now->subMinutes(2)->format('Y-m-d H:i:s.u');
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $at,
            'last_seen_at' => $now, 'created_at' => $at, 'updated_at' => $now,
        ]);
        DB::table('system_samples')->insert([
            'server_id' => $serverId, 'sampled_at' => $at,
            'cpu_user_percent' => 17.5, 'cpu_system_percent' => 8.25, 'cpu_idle_percent' => 72,
            'cpu_iowait_percent' => 2, 'cpu_steal_percent' => 0.25, 'thread_count' => 93,
            'swap_in_bytes_total' => 4096, 'swap_out_bytes_total' => 8192, 'oom_kill_total' => 0,
            'created_at' => $at, 'updated_at' => $at,
        ]);

        $request = Request::create('/api/telemetry/system/history', 'GET', [
            'from' => $now->subMinutes(3)->toIso8601String(), 'to' => $now->toIso8601String(), 'limit' => 10,
        ]);
        $response = (new TelemetryController)->systemHistory($request)->getData(true);

        self::assertSame(17.5, (float) $response['data'][0]['cpu_user_percent']);
        self::assertSame(8.25, (float) $response['data'][0]['cpu_system_percent']);
        self::assertSame(93, (int) $response['data'][0]['thread_count']);
        self::assertSame(0, (int) $response['data'][0]['oom_kill_total']);
    }

    public function test_filesystem_history_preserves_mount_identity_and_inode_gaps(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174000';
        $now = CarbonImmutable::now('UTC');
        $bucket = $now->subHours(10)->startOfMinute();
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $bucket,
            'last_seen_at' => $now, 'created_at' => $bucket, 'updated_at' => $now,
        ]);
        DB::table('filesystem_samples')->insert([
            'server_id' => $serverId, 'mount_point' => '/', 'device_name' => '/dev/mapper/root',
            'filesystem_type' => 'ext4', 'sampled_at' => $bucket->format('Y-m-d H:i:s.u'),
            'total_bytes' => 1000, 'used_bytes' => 600, 'available_bytes' => 350,
            'usage_percent' => 60.0, 'inodes_total' => 100, 'inodes_used' => 75,
            'inodes_available' => null, 'created_at' => $bucket, 'updated_at' => $bucket,
        ]);
        DB::table('filesystem_samples')->insert([
            'server_id' => $serverId, 'mount_point' => '/tmp', 'device_name' => '/dev/mapper/root',
            'filesystem_type' => 'ext4', 'sampled_at' => $bucket->format('Y-m-d H:i:s.u'),
            'total_bytes' => 1000, 'used_bytes' => 600, 'available_bytes' => 350,
            'usage_percent' => 60.0, 'inodes_total' => 100, 'inodes_used' => 75,
            'inodes_available' => null, 'created_at' => $bucket, 'updated_at' => $bucket,
        ]);
        DB::table('telemetry_rollups')->insert([
            'server_id' => $serverId, 'source' => 'filesystem', 'entity_id' => '/', 'bucket_seconds' => 900,
            'bucket_at' => $bucket->format('Y-m-d H:i:s'), 'sample_count' => 1,
            'metrics' => json_encode([
                'available_bytes' => ['count' => 1, 'min' => 350, 'max' => 350, 'sum' => 350],
                'usage_percent' => ['count' => 1, 'min' => 60, 'max' => 60, 'sum' => 60],
                'inodes_total' => ['count' => 1, 'min' => 100, 'max' => 100, 'sum' => 100],
                'inodes_used' => ['count' => 1, 'min' => 75, 'max' => 75, 'sum' => 75],
            ]), 'created_at' => $now, 'updated_at' => $now,
        ]);

        $latest = (new TelemetryController)->filesystemsLatest()->getData(true);
        self::assertSame('/', $latest['data'][0]['mount_point']);
        self::assertSame(['/', '/tmp'], $latest['data'][0]['mount_points']);
        self::assertNull($latest['data'][0]['inodes_available']);

        $request = Request::create('/api/telemetry/filesystems/history', 'GET', [
            'from' => $now->subHours(12)->toIso8601String(), 'to' => $now->toIso8601String(), 'limit' => 100,
        ]);
        $response = (new TelemetryController)->filesystemHistory($request)->getData(true);
        self::assertSame('rollup', $response['meta']['aggregation']);
        self::assertSame('/', $response['data'][0]['mount_point']);
        self::assertEquals(75.0, $response['data'][0]['inodes_used']);
        self::assertEquals(60.0, $response['data'][0]['usage_percent']);
    }

    public function test_directory_size_history_returns_only_measured_allowlisted_scopes_and_null_gaps(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174000';
        $now = CarbonImmutable::now('UTC')->startOfSecond();
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $now->subHours(2),
            'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $rows = [
            ['scope' => 'model_store', 'size_bytes' => 4096, 'availability' => 'available', 'reason_code' => null],
            ['scope' => 'system_journal', 'size_bytes' => null, 'availability' => 'unavailable', 'reason_code' => 'scan_timeout'],
        ];
        foreach ($rows as $row) {
            $at = $now->subMinutes(30)->format('Y-m-d H:i:s.u');
            DB::table('directory_size_samples')->insert([
                'server_id' => $serverId, ...$row, 'sampled_at' => $at, 'created_at' => $at, 'updated_at' => $at,
            ]);
        }
        $request = Request::create('/api/telemetry/directories/history', 'GET', [
            'from' => $now->subHours(1)->toIso8601String(), 'to' => $now->toIso8601String(), 'limit' => 100,
        ]);

        $response = (new TelemetryController)->directorySizesHistory($request)->getData(true);

        self::assertSame(2, $response['meta']['count']);
        self::assertSame(43200, $response['meta']['resolution_seconds']);
        self::assertSame('model_store', $response['data'][0]['scope']);
        self::assertEquals(4096, $response['data'][0]['size_bytes']);
        self::assertSame('system_journal', $response['data'][1]['scope']);
        self::assertNull($response['data'][1]['size_bytes']);
        self::assertSame('scan_timeout', $response['data'][1]['reason_code']);
        self::assertArrayNotHasKey('path', $response['data'][0]);
    }

    public function test_directory_size_retention_uses_storage_policy_without_touching_other_data(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174000';
        $now = CarbonImmutable::now('UTC');
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $now->subYears(2),
            'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        foreach ([$now->subDays(500), $now->subDays(10)] as $at) {
            $sampledAt = $at->format('Y-m-d H:i:s.u');
            DB::table('directory_size_samples')->insert([
                'server_id' => $serverId, 'scope' => 'model_store', 'sampled_at' => $sampledAt,
                'size_bytes' => 4096, 'availability' => 'available', 'created_at' => $sampledAt, 'updated_at' => $sampledAt,
            ]);
        }

        self::assertSame(0, Artisan::call('telemetry:prune', ['--once' => true]));

        self::assertSame(1, DB::table('directory_size_samples')->count());
        self::assertSame('model_store', DB::table('directory_size_samples')->value('scope'));
        self::assertSame(1, DB::table('telemetry_servers')->count());
    }

    public function test_container_cgroup_history_preserves_nullable_limits_and_raw_counters(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174000';
        $containerId = str_repeat('a', 64);
        $now = CarbonImmutable::now('UTC');
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $now->subMinutes(1),
            'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        foreach ([['at' => $now->subSeconds(30), 'cpu' => 1000], ['at' => $now, 'cpu' => 2500]] as $sample) {
            $at = $sample['at']->format('Y-m-d H:i:s.u');
            DB::table('container_samples')->insert([
                'server_id' => $serverId, 'container_id' => $containerId, 'sampled_at' => $at,
                'scope_populated' => true, 'memory_current_bytes' => 4096, 'memory_limit_bytes' => null,
                'cpu_usage_usec' => $sample['cpu'], 'pids_current' => 2, 'pids_limit' => null,
                'created_at' => $at, 'updated_at' => $at,
            ]);
        }

        $request = Request::create('/api/telemetry/containers/history', 'GET', [
            // ISO-8601 without fractional seconds truncates the upper bound; extend it
            // so the sample inserted with microseconds is inside the requested range.
            'from' => $now->subMinute()->toIso8601String(), 'to' => $now->addMinute()->toIso8601String(), 'limit' => 100,
        ]);
        $response = (new TelemetryController)->containersHistory($request)->getData(true);

        self::assertCount(2, $response['data']);
        self::assertSame($containerId, $response['data'][0]['container_id']);
        self::assertSame(1, (int) $response['data'][0]['scope_populated']);
        self::assertNull($response['data'][0]['memory_limit_bytes']);
        self::assertSame(2500, (int) $response['data'][1]['cpu_usage_usec']);
    }

    public function test_gpu_history_is_scoped_to_the_uuid_and_returns_supported_diagnostics(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174000';
        $gpuUuid = 'GPU-test-card-a';
        $otherUuid = 'GPU-test-card-b';
        $now = CarbonImmutable::now('UTC');
        $sampledAt = $now->subMinutes(5)->format('Y-m-d H:i:s.u');
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $sampledAt,
            'last_seen_at' => $now, 'created_at' => $sampledAt, 'updated_at' => $now,
        ]);
        foreach ([$gpuUuid, $otherUuid] as $index => $uuid) {
            DB::table('gpu_inventory')->insert([
                'server_id' => $serverId, 'gpu_uuid' => $uuid, 'gpu_index' => $index,
                'name' => 'Test GPU', 'first_seen_at' => $sampledAt, 'last_seen_at' => $now,
                'created_at' => $sampledAt, 'updated_at' => $now,
            ]);
            DB::table('gpu_samples')->insert([
                'server_id' => $serverId, 'gpu_uuid' => $uuid, 'sampled_at' => $sampledAt,
                'temperature_c' => 42 + $index, 'gpu_utilization_percent' => 10 + $index,
                'pcie_generation_current' => 1, 'pcie_width_current' => 1,
                'pcie_rx_bytes_total' => null, 'pcie_tx_bytes_total' => null,
                'created_at' => $sampledAt, 'updated_at' => $sampledAt,
            ]);
        }

        $request = Request::create('/api/telemetry/gpus/'.$gpuUuid.'/history', 'GET', [
            'from' => $now->subMinutes(10)->toIso8601String(), 'to' => $now->toIso8601String(), 'limit' => 100,
        ]);
        $response = (new TelemetryController)->gpuHistory($request, $gpuUuid)->getData(true);

        self::assertCount(1, $response['data']);
        self::assertSame($gpuUuid, $response['data'][0]['gpu_uuid']);
        self::assertSame(1, (int) $response['data'][0]['pcie_generation_current']);
        self::assertArrayHasKey('pcie_rx_bytes_total', $response['data'][0]);
        self::assertNull($response['data'][0]['pcie_rx_bytes_total']);
    }

    public function test_gpu_rollups_preserve_pstate_observation_distribution(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174000';
        $gpuUuid = 'GPU-pstate-card';
        $now = CarbonImmutable::parse('2026-12-13 12:35:00', 'UTC');
        CarbonImmutable::setTestNow($now);
        $bucket = $now->subMinutes(10)->startOfMinute();
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $bucket,
            'last_seen_at' => $now, 'created_at' => $bucket, 'updated_at' => $now,
        ]);
        DB::table('gpu_inventory')->insert([
            'server_id' => $serverId, 'gpu_uuid' => $gpuUuid, 'gpu_index' => 0,
            'name' => 'Test GPU', 'first_seen_at' => $bucket, 'last_seen_at' => $now,
            'created_at' => $bucket, 'updated_at' => $now,
        ]);
        foreach (['P0', 'P8'] as $index => $state) {
            $at = $bucket->addSeconds(5 + (5 * $index))->format('Y-m-d H:i:s.u');
            DB::table('gpu_samples')->insert([
                'server_id' => $serverId, 'gpu_uuid' => $gpuUuid, 'sampled_at' => $at, 'pstate' => $state,
                'pcie_generation_current' => 1, 'pcie_width_current' => 1,
                'created_at' => $at, 'updated_at' => $at,
            ]);
        }
        $fresh = $now->format('Y-m-d H:i:s.u');
        DB::table('system_samples')->insert([
            'server_id' => $serverId, 'sampled_at' => $fresh, 'ai_disk_free_bytes' => 50_000_000_000,
            'created_at' => $fresh, 'updated_at' => $fresh,
        ]);

        self::assertSame(0, Artisan::call('telemetry:aggregate'));
        $minuteRollup = DB::table('telemetry_rollups')->where('source', 'gpu')->where('entity_id', $gpuUuid)
            ->where('bucket_seconds', 60)->first();
        self::assertNotNull($minuteRollup);
        $metrics = json_decode((string) $minuteRollup->metrics, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1.0, $metrics['pstate:p0']['sum']);
        self::assertSame(1.0, $metrics['pstate:p8']['sum']);

        $request = Request::create('/api/telemetry/gpus/'.$gpuUuid.'/history', 'GET', [
            'from' => $now->subHours(12)->toIso8601String(), 'to' => $now->toIso8601String(), 'limit' => 100,
        ]);
        $response = (new TelemetryController)->gpuHistory($request, $gpuUuid)->getData(true);
        $stateBucket = collect($response['data'])->firstWhere('pstate_observation_count', 2);
        self::assertNotNull($stateBucket);
        self::assertSame(['P0' => 1, 'P8' => 1], (array) $stateBucket['pstate_observations']);
        CarbonImmutable::setTestNow();
    }

    public function test_gpu_process_history_separates_lifecycles_and_returns_vram_samples(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174000';
        $gpuUuid = 'GPU-process-card';
        $now = CarbonImmutable::now('UTC');
        $firstSeen = $now->subMinutes(2)->format('Y-m-d H:i:s.u');
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $firstSeen,
            'last_seen_at' => $now, 'created_at' => $firstSeen, 'updated_at' => $now,
        ]);
        DB::table('gpu_inventory')->insert([
            'server_id' => $serverId, 'gpu_uuid' => $gpuUuid, 'gpu_index' => 0,
            'name' => 'Test GPU', 'first_seen_at' => $firstSeen, 'last_seen_at' => $now,
            'created_at' => $firstSeen, 'updated_at' => $now,
        ]);
        $ids = [];
        foreach ([['test-active', null], ['test-completed', $now->subMinute()->format('Y-m-d H:i:s.u')]] as [$key, $ended]) {
            $ids[] = DB::table('gpu_process_lifecycles')->insertGetId([
                'server_id' => $serverId, 'process_key' => $key, 'gpu_uuid' => $gpuUuid,
                'pid' => $key === 'test-active' ? 100 : 101, 'boot_id' => 'test-boot',
                'identity_confident' => false, 'process_name' => 'llama-server', 'workload_type' => 'unknown',
                'first_seen_at' => $firstSeen, 'last_seen_at' => $now, 'ended_observed_at' => $ended,
                'peak_vram_bytes' => 1_000_000, 'created_at' => $firstSeen, 'updated_at' => $now,
            ]);
        }
        DB::table('gpu_process_samples')->insert([
            'process_lifecycle_id' => $ids[0], 'sampled_at' => $now->subSeconds(10)->format('Y-m-d H:i:s.u'),
            'model_id' => 'qwen-test',
            'used_vram_bytes' => 900_000, 'gpu_utilization_percent' => 42.5,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        $activeRequest = Request::create('/api/telemetry/gpus/'.$gpuUuid.'/processes', 'GET', ['state' => 'active']);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $active = (new TelemetryController)->gpuProcesses($activeRequest, $gpuUuid)->getData(true);
        $processQueries = DB::getQueryLog();
        DB::disableQueryLog();
        self::assertSame(1, count(array_filter(
            $processQueries,
            static fn (array $query): bool => str_contains(strtolower($query['query']), 'gpu_process_samples'),
        )));
        $completedRequest = Request::create('/api/telemetry/gpus/'.$gpuUuid.'/processes', 'GET', ['state' => 'completed']);
        $completed = (new TelemetryController)->gpuProcesses($completedRequest, $gpuUuid)->getData(true);
        $historyRequest = Request::create('/api/telemetry/gpu-processes/'.$ids[0].'/history', 'GET', [
            'from' => $now->subMinutes(1)->toIso8601String(), 'to' => $now->toIso8601String(),
        ]);
        $history = (new TelemetryController)->gpuProcessHistory($historyRequest, $ids[0])->getData(true);

        self::assertCount(1, $active['data']);
        self::assertNull($active['data'][0]['ended_observed_at']);
        self::assertSame(42.5, (float) $active['data'][0]['last_gpu_utilization_percent']);
        self::assertSame($now->subSeconds(10)->format('Y-m-d H:i:s.u'), $active['data'][0]['last_gpu_sampled_at']);
        self::assertSame(900_000, (int) $active['data'][0]['last_used_vram_bytes']);
        self::assertSame('qwen-test', $active['data'][0]['last_model_id']);
        self::assertCount(1, $completed['data']);
        self::assertNotNull($completed['data'][0]['ended_observed_at']);
        self::assertNull($completed['data'][0]['last_gpu_utilization_percent']);
        self::assertStringContainsString('последнее наблюдение', $active['meta']['identity_note']);
        self::assertSame(900_000, (int) $history['data'][0]['used_vram_bytes']);
        self::assertSame(42.5, (float) $history['data'][0]['gpu_utilization_percent']);
        self::assertSame('qwen-test', $history['data'][0]['model_id']);
    }

    public function test_gpu_process_workload_classification_uses_only_exact_known_sources_and_never_guesses_model(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174000';
        $gpuUuid = 'GPU-workload-card';
        $now = CarbonImmutable::now('UTC');
        $at = $now->format('Y-m-d H:i:s.u');
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $now,
            'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('gpu_inventory')->insert([
            'server_id' => $serverId, 'gpu_uuid' => $gpuUuid, 'gpu_index' => 0,
            'name' => 'Test GPU', 'first_seen_at' => $now, 'last_seen_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        $record = [
            'server_id' => $serverId,
            'sampled_at' => $at,
            'data' => [
                ['gpu_uuid' => $gpuUuid, 'pid' => 101, 'boot_id' => 'boot-a', 'process_start_ticks' => 1010, 'process_name' => 'llama-server'],
                ['gpu_uuid' => $gpuUuid, 'pid' => 102, 'boot_id' => 'boot-a', 'process_start_ticks' => 1020, 'process_name' => 'python', 'service_unit' => 'ai-comfyui.service'],
                ['gpu_uuid' => $gpuUuid, 'pid' => 103, 'boot_id' => 'boot-a', 'process_start_ticks' => 1030, 'process_name' => 'python', 'service_unit' => 'ai-vision-api.service'],
                ['gpu_uuid' => $gpuUuid, 'pid' => 104, 'boot_id' => 'boot-a', 'process_start_ticks' => 1040, 'process_name' => 'python', 'service_unit' => 'untrusted.service'],
            ],
        ];
        $command = new CollectTelemetryCommand;
        $persist = new \ReflectionMethod($command, 'persistGpuProcesses');
        $persist->setAccessible(true);
        $persist->invoke($command, $record, $at);

        $workloads = DB::table('gpu_process_lifecycles')->orderBy('pid')->get(['pid', 'workload_type', 'model_id']);
        self::assertSame(['llm', 'image_generation', 'vision', 'unknown'], $workloads->pluck('workload_type')->all());
        self::assertSame([null, null, null, null], $workloads->pluck('model_id')->all());

        $record['data'][3]['service_unit'] = 'ai-control-center-host-agent.service';
        $persist->invoke($command, $record, $at);
        self::assertSame('system', DB::table('gpu_process_lifecycles')->where('pid', 104)->value('workload_type'));
        self::assertSame(4, DB::table('gpu_process_lifecycles')->count());
    }

    public function test_gpu_process_model_attribution_requires_unique_fresh_router_evidence(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174000';
        $gpuUuid = 'GPU-model-link-card';
        $sampleTime = CarbonImmutable::now('UTC')->startOfSecond();
        $at = $sampleTime->format('Y-m-d H:i:s.u');
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $sampleTime,
            'last_seen_at' => $sampleTime, 'created_at' => $sampleTime, 'updated_at' => $sampleTime,
        ]);
        DB::table('gpu_inventory')->insert([
            'server_id' => $serverId, 'gpu_uuid' => $gpuUuid, 'gpu_index' => 0,
            'name' => 'Test GPU', 'first_seen_at' => $sampleTime, 'last_seen_at' => $sampleTime,
            'created_at' => $sampleTime, 'updated_at' => $sampleTime,
        ]);

        $process = [
            'gpu_uuid' => $gpuUuid, 'pid' => 501, 'boot_id' => 'boot-model-link', 'process_start_ticks' => 9010,
            'process_name' => 'llama-server', 'service_unit' => 'ai-llama-server.service',
        ];
        $processRecord = ['type' => 'gpu_processes', 'server_id' => $serverId, 'sampled_at' => $at, 'data' => [$process]];
        $loadedRecord = [
            'type' => 'models',
            'server_id' => $serverId, 'sampled_at' => $sampleTime->addSeconds(5)->format('Y-m-d H:i:s.u'),
            'data' => [['model_id' => 'qwen4-original', 'status' => 'loaded']],
        ];
        $command = new CollectTelemetryCommand;
        $persist = new \ReflectionMethod($command, 'persistGpuProcesses');
        $persist->setAccessible(true);
        $persistBatch = new \ReflectionMethod($command, 'persistBatch');
        $persistBatch->setAccessible(true);

        $persistBatch->invoke($command, [$processRecord, $loadedRecord], $serverId);
        self::assertNull(DB::table('gpu_process_lifecycles')->where('pid', 501)->value('model_id'));
        self::assertSame('qwen4-original', DB::table('gpu_process_samples')->value('model_id'));

        $ambiguousRecord = $loadedRecord;
        $ambiguousRecord['data'][] = ['model_id' => 'other-loaded-model', 'status' => 'loaded'];
        $ambiguousAt = $sampleTime->addSeconds(10)->format('Y-m-d H:i:s.u');
        $persist->invoke($command, [...$processRecord, 'sampled_at' => $ambiguousAt], $ambiguousAt, [$ambiguousRecord]);
        self::assertNull(DB::table('gpu_process_samples')->where('sampled_at', $ambiguousAt)->value('model_id'));

        $staleRecord = $loadedRecord;
        $staleRecord['sampled_at'] = $sampleTime->addSeconds(28)->format('Y-m-d H:i:s.u');
        $staleAt = $sampleTime->addSeconds(20)->format('Y-m-d H:i:s.u');
        $persist->invoke($command, [...$processRecord, 'sampled_at' => $staleAt], $staleAt, [$staleRecord]);
        self::assertNull(DB::table('gpu_process_samples')->where('sampled_at', $staleAt)->value('model_id'));

        $tiedAt = $sampleTime->addSeconds(40)->format('Y-m-d H:i:s.u');
        $earlierLoadedRecord = [...$loadedRecord, 'sampled_at' => $sampleTime->addSeconds(35)->format('Y-m-d H:i:s.u')];
        $laterLoadedRecord = [
            ...$loadedRecord,
            'sampled_at' => $sampleTime->addSeconds(45)->format('Y-m-d H:i:s.u'),
            'data' => [['model_id' => 'qwen4-other', 'status' => 'loaded']],
        ];
        $persist->invoke($command, [...$processRecord, 'sampled_at' => $tiedAt], $tiedAt, [$earlierLoadedRecord, $laterLoadedRecord]);
        self::assertNull(DB::table('gpu_process_samples')->where('sampled_at', $tiedAt)->value('model_id'));

        $wrongProcess = $process;
        $wrongProcess['service_unit'] = 'untrusted.service';
        $wrongAt = $sampleTime->addSeconds(30)->format('Y-m-d H:i:s.u');
        $freshLoadedRecord = [...$loadedRecord, 'sampled_at' => $wrongAt];
        $persist->invoke($command, [...$processRecord, 'sampled_at' => $wrongAt, 'data' => [$wrongProcess]], $wrongAt, [$freshLoadedRecord]);
        self::assertNull(DB::table('gpu_process_samples')->where('sampled_at', $wrongAt)->value('model_id'));
    }
}
