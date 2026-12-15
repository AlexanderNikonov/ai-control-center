<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ServiceTransitionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public function test_it_reports_observed_service_state_and_restart_changes_without_claiming_exact_transition_times(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174040';
        $from = CarbonImmutable::parse('2026-12-12 12:00:00', 'UTC');
        $this->insertServer($serverId, $from);
        $this->insertSample($serverId, 'ai-llama-server.service', $from->subSeconds(15), 'active', 'running', 1);
        $this->insertSample($serverId, 'ai-llama-server.service', $from->addSeconds(15), 'failed', 'failed', 2);
        $this->insertSample($serverId, 'ai-vision-api.service', $from->subSeconds(15), 'active', 'running', 3);
        $this->insertSample($serverId, 'ai-vision-api.service', $from->addSeconds(30), 'active', 'running', 5);

        $response = $this->actingAs($this->makeUser(), 'sanctum')->getJson('/api/telemetry/services/transitions?'.http_build_query([
            'from' => $from->toIso8601String(), 'to' => $from->addMinute()->toIso8601String(),
        ]));

        $response->assertOk()->assertJsonPath('meta.timestamps_are_observation_times', true)
            ->assertJsonPath('meta.source', 'sampled_service_state_transitions')
            ->assertJsonCount(2, 'data')
            ->assertJsonFragment(['unit' => 'ai-llama-server.service', 'sample_gap_seconds' => 30])
            ->assertJsonFragment(['unit' => 'ai-llama-server.service', 'kind' => 'state_change', 'from_state' => 'active', 'to_state' => 'failed', 'restart_delta' => 1])
            ->assertJsonFragment(['unit' => 'ai-vision-api.service', 'kind' => 'restart_count_increase', 'restart_delta' => 2]);
    }

    public function test_transition_endpoint_requires_authentication_and_validates_the_range(): void
    {
        $this->getJson('/api/telemetry/services/transitions')->assertUnauthorized();
        $this->actingAs($this->makeUser(), 'sanctum')
            ->getJson('/api/telemetry/services/transitions?from=2026-12-13&to=2026-12-12')->assertUnprocessable();
    }

    public function test_history_allows_observed_audio_embedding_demo_and_database_services_only(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174041';
        $at = CarbonImmutable::parse('2026-12-13 12:00:00', 'UTC');
        $this->insertServer($serverId, $at);
        $this->insertSample($serverId, 'mariadb.service', $at, 'active', 'running', 0);

        $this->actingAs($this->makeUser(), 'sanctum')
            ->getJson('/api/telemetry/services/mariadb.service/history?'.http_build_query([
                'from' => $at->subMinute()->toIso8601String(), 'to' => $at->addMinute()->toIso8601String(),
            ]))
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.unit', 'mariadb.service');

        $this->getJson('/api/telemetry/services/unknown.service/history')->assertNotFound();
    }

    private function insertServer(string $id, CarbonImmutable $now): void
    {
        DB::table('telemetry_servers')->insert([
            'id' => $id, 'hostname' => 'test-host', 'first_seen_at' => $now, 'last_seen_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function insertSample(string $serverId, string $unit, CarbonImmutable $at, string $active, string $sub, int $restarts): void
    {
        DB::table('service_samples')->insert([
            'server_id' => $serverId, 'unit' => $unit, 'sampled_at' => $at->format('Y-m-d H:i:s.u'),
            'active_state' => $active, 'sub_state' => $sub, 'restart_count' => $restarts,
            'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    private function makeUser(): User
    {
        return User::create([
            'name' => 'Transition Tester', 'email' => 'transitions@example.test',
            'password' => Hash::make('test-only-password'), 'role' => 'admin',
        ]);
    }
}
