<?php

namespace Tests\Feature;

use App\Models\GpuMetric;
use App\Models\SystemMetric;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LegacyMetricHistoryRangeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public function test_history_hours_parameter_matches_client_contract_for_system_and_gpu(): void
    {
        $user = User::create(['name' => 'Metrics Reader', 'email' => 'metrics-reader@example.test', 'password' => 'password']);
        $this->actingAs($user);

        (new SystemMetric)->forceFill($this->systemSample(now()->subHours(1)))->save();
        (new SystemMetric)->forceFill($this->systemSample(now()->subHours(3)))->save();
        (new GpuMetric)->forceFill($this->gpuSample(now()->subHours(1)))->save();
        (new GpuMetric)->forceFill($this->gpuSample(now()->subHours(3)))->save();

        $this->getJson('/api/system/metrics/history?hours=2')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/gpu/metrics/history?hours=2')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/system/metrics/history?minutes=120')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/gpu/metrics/history?minutes=120')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_history_range_rejects_out_of_bounds_and_ambiguous_values(): void
    {
        $user = User::create(['name' => 'Metrics Reader', 'email' => 'metrics-range@example.test', 'password' => 'password']);
        $this->actingAs($user);

        $this->getJson('/api/system/metrics/history?hours=0')->assertUnprocessable();
        $this->getJson('/api/gpu/metrics/history?hours=721')->assertUnprocessable();
        $this->getJson('/api/system/metrics/history?minutes=43201')->assertUnprocessable();
        $this->getJson('/api/gpu/metrics/history?hours=2&minutes=120')->assertUnprocessable();
    }

    /** @return array<string, int|string> */
    private function systemSample(Carbon $at): array
    {
        return [
            'cpu_usage' => 12, 'memory_used' => 1024, 'memory_total' => 4096,
            'disk_used' => 1000, 'disk_total' => 8000, 'network_rx' => 15, 'network_tx' => 25,
            'load_1' => 1, 'load_5' => 1, 'load_15' => 1, 'created_at' => $at, 'updated_at' => $at,
        ];
    }

    /** @return array<string, int|string> */
    private function gpuSample(Carbon $at): array
    {
        return [
            'gpu_index' => 0, 'gpu_name' => 'Test GPU', 'gpu_uuid' => 'GPU-test', 'pci_bus_id' => '0000:01:00.0',
            'driver_version' => 'test', 'compute_capability' => '6.1', 'temperature' => 35,
            'power_usage' => 40, 'power_limit' => 180, 'memory_total' => 8192, 'memory_used' => 1024,
            'memory_free' => 7168, 'gpu_utilization' => 10, 'pstate' => 'P0', 'fan_speed' => 40,
            'created_at' => $at, 'updated_at' => $at,
        ];
    }
}
