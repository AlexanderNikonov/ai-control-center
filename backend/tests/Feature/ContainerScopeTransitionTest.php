<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ContainerScopeTransitionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);

        $at = CarbonImmutable::parse('2026-12-13T12:00:00Z')->format('Y-m-d H:i:s.u');
        DB::table('telemetry_servers')->insert([
            'id' => '123e4567-e89b-12d3-a456-426614174000', 'hostname' => 'test-host',
            'first_seen_at' => $at, 'last_seen_at' => $at, 'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    public function test_history_endpoint_is_authorized_and_returns_detection_intervals(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174000';
        $from = CarbonImmutable::parse('2026-12-13T12:00:15Z');
        foreach ([['appeared_in_cgroup', 'a', 1], ['no_longer_observed', 'b', 2]] as [$type, $letter, $offset]) {
            $observedAt = $from->addSeconds($offset)->format('Y-m-d H:i:s.u');
            DB::table('container_scope_events')->insert([
                'server_id' => $serverId,
                'event_key' => hash('sha256', $type.$letter),
                'container_id' => str_repeat($letter, 64),
                'event_type' => $type,
                'previous_sampled_at' => $from->format('Y-m-d H:i:s.u'),
                'observed_at' => $observedAt,
                'sample_gap_seconds' => 15,
                'previous_scope_populated' => $type === 'no_longer_observed' ? 1 : null,
                'scope_populated' => $type === 'appeared_in_cgroup' ? 1 : null,
                'created_at' => $observedAt, 'updated_at' => $observedAt,
            ]);
        }

        $unauthorized = $this->getJson('/api/telemetry/containers/transitions');
        $unauthorized->assertUnauthorized();

        $response = $this->actingAs($this->makeUser(), 'sanctum')->getJson('/api/telemetry/containers/transitions?'.http_build_query([
            'from' => $from->toIso8601String(),
            'to' => $from->addSeconds(5)->toIso8601String(),
            'limit' => 1,
        ]));

        $response->assertOk()->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.event_type', 'appeared_in_cgroup')
            ->assertJsonPath('meta.timestamps_are_detection_intervals', true)
            ->assertJsonPath('meta.scope_events_are_docker_lifecycle_proof', false)
            ->assertJsonPath('meta.max_compared_sample_gap_seconds', 45)
            ->assertJsonPath('meta.has_more', true);
    }

    public function test_reversed_range_is_rejected(): void
    {
        $this->actingAs($this->makeUser(), 'sanctum')
            ->getJson('/api/telemetry/containers/transitions?from=2026-12-13T12:01:00Z&to=2026-12-13T12:00:00Z')
            ->assertUnprocessable();
    }

    private function makeUser(): User
    {
        return User::create([
            'name' => 'Transition Tester', 'email' => 'transitions@example.test',
            'password' => Hash::make('test-only-password'), 'role' => 'admin',
        ]);
    }
}
