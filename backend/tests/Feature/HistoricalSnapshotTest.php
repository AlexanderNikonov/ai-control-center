<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class HistoricalSnapshotTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public function test_authenticated_snapshot_returns_only_fresh_raw_as_of_data_and_overlapping_request_metadata(): void
    {
        $selectedAt = CarbonImmutable::parse('2026-12-13T10:00:10Z');
        $sampledAt = $selectedAt->subSeconds(5)->format('Y-m-d H:i:s.u');
        $staleAt = $selectedAt->subSeconds(60)->format('Y-m-d H:i:s.u');
        $serverId = '123e4567-e89b-12d3-a456-426614174030';
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $sampledAt,
            'last_seen_at' => $sampledAt, 'created_at' => $sampledAt, 'updated_at' => $sampledAt,
        ]);
        DB::table('system_samples')->insert([
            'server_id' => $serverId, 'sampled_at' => $sampledAt, 'cpu_usage_percent' => 23.5,
            'memory_used_bytes' => 4096, 'created_at' => $sampledAt, 'updated_at' => $sampledAt,
        ]);
        foreach ([['GPU-fresh', 0], ['GPU-stale', 1]] as [$uuid, $index]) {
            DB::table('gpu_inventory')->insert([
                'server_id' => $serverId, 'gpu_uuid' => $uuid, 'gpu_index' => $index, 'name' => 'Test GPU '.$index,
                'first_seen_at' => $staleAt, 'last_seen_at' => $sampledAt, 'created_at' => $staleAt, 'updated_at' => $sampledAt,
            ]);
            DB::table('gpu_samples')->insert([
                'server_id' => $serverId, 'gpu_uuid' => $uuid,
                'sampled_at' => $uuid === 'GPU-fresh' ? $sampledAt : $staleAt,
                'temperature_c' => 41 + $index, 'gpu_utilization_percent' => 17,
                'memory_total_bytes' => 8_000_000_000, 'memory_used_bytes' => 7_000_000_000,
                'power_usage_watts' => 45, 'created_at' => $sampledAt, 'updated_at' => $sampledAt,
            ]);
        }
        DB::table('model_inventory')->insert([
            'server_id' => $serverId, 'model_id' => 'qwen-test', 'display_name' => 'Qwen test', 'status' => 'loaded',
            'first_seen_at' => $sampledAt, 'last_seen_at' => $sampledAt, 'created_at' => $sampledAt, 'updated_at' => $sampledAt,
        ]);
        DB::table('model_runtime_samples')->insert([
            'server_id' => $serverId, 'model_id' => 'qwen-test', 'sampled_at' => $sampledAt, 'status' => 'loaded',
            'active_slots' => 1, 'context_per_slot' => 131072, 'requests_processing' => 1, 'requests_deferred' => 0,
            'created_at' => $sampledAt, 'updated_at' => $sampledAt,
        ]);
        DB::table('llm_requests')->insert([
            [
                'server_id' => $serverId, 'request_id' => '5f085359-3976-47c2-9576-a340e94942f1',
                'model_id' => 'qwen-test', 'endpoint' => 'responses', 'client_source' => 'opencode', 'client_source_basis' => 'reported_user_agent',
                'status' => 'in_progress', 'started_at' => $selectedAt->subSeconds(2), 'finished_at' => null, 'queue_wait_ms' => 150,
                'created_at' => $sampledAt, 'updated_at' => $sampledAt,
            ],
            [
                'server_id' => $serverId, 'request_id' => '5f085359-3976-47c2-9576-a340e94942f2',
                'model_id' => 'qwen-test', 'endpoint' => 'responses', 'client_source' => 'unknown', 'client_source_basis' => 'unknown',
                'status' => 'completed', 'started_at' => $selectedAt->subSeconds(4), 'finished_at' => $selectedAt->subSeconds(1), 'queue_wait_ms' => null,
                'created_at' => $sampledAt, 'updated_at' => $sampledAt,
            ],
        ]);

        $this->actingAs($this->makeUser(), 'sanctum');
        $response = $this->getJson('/api/telemetry/snapshot?'.http_build_query(['at' => $selectedAt->toIso8601String()]));

        $response->assertOk()
            ->assertJsonPath('data.server.hostname', 'test-host')
            ->assertJsonPath('data.system.availability', 'available')
            ->assertJsonPath('data.system.data.cpu_usage_percent', 23.5)
            ->assertJsonPath('data.gpus.0.availability', 'available')
            ->assertJsonPath('data.gpus.0.data.temperature_c', 41)
            ->assertJsonPath('data.gpus.1.availability', 'stale')
            ->assertJsonPath('data.gpus.1.data', null)
            ->assertJsonPath('data.models.0.data.context_per_slot', 131072)
            ->assertJsonPath('data.active_requests.0.request_id', '5f085359-3976-47c2-9576-a340e94942f1')
            ->assertJsonPath('meta.rollups_used_as_exact_snapshot', false)
            ->assertJsonMissingPath('data.active_requests.0.prompt');
        self::assertCount(1, $response->json('data.active_requests'));
    }

    public function test_snapshot_requires_auth_and_rejects_an_invalid_timestamp(): void
    {
        $this->getJson('/api/telemetry/snapshot?at=2026-12-13T10:00:00Z')->assertUnauthorized();
        $this->actingAs($this->makeUser(), 'sanctum')
            ->getJson('/api/telemetry/snapshot?at=invalid')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('at');
    }

    private function makeUser(): User
    {
        return User::create(['name' => 'Snapshot Tester', 'email' => 'snapshot@example.test', 'password' => 'test-only-password']);
    }
}
