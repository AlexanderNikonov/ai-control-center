<?php

namespace Tests\Feature;

use App\Http\Controllers\TelemetryController;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DiskLatencyTelemetryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public function test_disk_history_exposes_cumulative_read_and_write_service_time_counters(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174000';
        $now = CarbonImmutable::now('UTC');
        $sampledAt = $now->subSeconds(5)->format('Y-m-d H:i:s.u');
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $sampledAt,
            'last_seen_at' => $sampledAt, 'created_at' => $sampledAt, 'updated_at' => $sampledAt,
        ]);
        DB::table('disk_samples')->insert([
            'server_id' => $serverId, 'device_name' => 'nvme0n1', 'sampled_at' => $sampledAt,
            'read_operations_total' => 100, 'read_time_ms_total' => 350,
            'write_operations_total' => 20, 'write_time_ms_total' => 140,
            'created_at' => $sampledAt, 'updated_at' => $sampledAt,
        ]);
        $request = Request::create('/api/telemetry/disks/history', 'GET', [
            'from' => $now->subMinute()->toIso8601String(), 'to' => $now->toIso8601String(),
        ]);

        $response = (new TelemetryController)->diskHistory($request)->getData(true);

        self::assertTrue($response['success']);
        self::assertSame('nvme0n1', $response['data'][0]['device_name']);
        self::assertEquals(350, $response['data'][0]['read_time_ms_total']);
        self::assertEquals(140, $response['data'][0]['write_time_ms_total']);
    }
}
