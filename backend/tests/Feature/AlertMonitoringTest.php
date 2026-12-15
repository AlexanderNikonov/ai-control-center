<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AlertMonitoringTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public function test_it_opens_groups_and_recovers_an_incident_after_hold_and_hysteresis(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174030';
        $gpuUuid = 'GPU-test-alert';
        $now = CarbonImmutable::now('UTC');
        $this->seedHost($serverId, $gpuUuid, $now, 90);

        Artisan::call('alerts:evaluate', ['--once' => true]);
        self::assertSame(0, DB::table('alert_incidents')->count(), 'Hold time should prevent a one-sample alert.');

        $now = $now->addSeconds(61);
        $this->addGpuSample($serverId, $gpuUuid, $now, 90);
        CarbonImmutable::setTestNow($now);
        Artisan::call('alerts:evaluate', ['--once' => true]);
        Artisan::call('alerts:evaluate', ['--once' => true]);
        self::assertSame(1, DB::table('alert_incidents')->where('status', 'active')->count());

        $now = $now->addSeconds(61);
        $this->addGpuSample($serverId, $gpuUuid, $now, 70);
        CarbonImmutable::setTestNow($now);
        Artisan::call('alerts:evaluate', ['--once' => true]);
        self::assertSame(1, DB::table('alert_incidents')->where('status', 'active')->count(), 'Recovery grace time must prevent flapping.');

        $now = $now->addSeconds(61);
        $this->addGpuSample($serverId, $gpuUuid, $now, 70);
        CarbonImmutable::setTestNow($now);
        Artisan::call('alerts:evaluate', ['--once' => true]);
        self::assertSame(1, DB::table('alert_incidents')->where('status', 'recovered')->count());
        self::assertSame(1, DB::table('alert_incidents')->count(), 'Repeated evaluations must update one incident, not create duplicates.');
    }

    public function test_rule_mutations_are_admin_only_and_disk_floor_cannot_be_lowered(): void
    {
        $user = $this->makeUser('user');
        $this->actingAs($user, 'sanctum')->putJson('/api/alerts/rules/ai_disk_free', ['critical_threshold' => 100])->assertForbidden();

        $admin = $this->makeUser('admin');
        $this->actingAs($admin, 'sanctum')->putJson('/api/alerts/rules/ai_disk_free', ['critical_threshold' => 100])->assertUnprocessable();
        $this->actingAs($admin, 'sanctum')->putJson('/api/alerts/rules/gpu_vram_free', ['critical_threshold' => 100])->assertUnprocessable();
        $this->actingAs($admin, 'sanctum')->putJson('/api/alerts/rules/gpu_temperature', ['critical_threshold' => 81])->assertUnprocessable();
        $this->actingAs($admin, 'sanctum')->putJson('/api/alerts/rules/gpu_temperature', ['warning_threshold' => 90, 'critical_threshold' => 80])->assertUnprocessable();
        $this->actingAs($admin, 'sanctum')->putJson('/api/alerts/rules/gpu_temperature', ['warning_threshold' => 78, 'critical_threshold' => 80])->assertOk();
        self::assertEquals(78.0, (float) DB::table('alert_rules')->where('rule_key', 'gpu_temperature')->value('warning_threshold'));
    }

    public function test_slow_first_output_rule_is_visible_but_disabled_until_admin_enables_it(): void
    {
        $this->getJson('/api/alerts')->assertUnauthorized();
        $user = $this->makeUser('user');
        $response = $this->actingAs($user, 'sanctum')->getJson('/api/alerts')->assertOk();
        $rule = collect($response->json('data.rules'))->firstWhere('key', 'llm_backend_first_output');
        self::assertNotNull($rule);
        self::assertTrue($rule['supported']);
        self::assertFalse($rule['enabled']);
        self::assertEquals(30000, $rule['warning_threshold']);
        self::assertEquals(60000, $rule['critical_threshold']);
        self::assertStringContainsString('после получения GPU-слота', $rule['description']);
        $errorRule = collect($response->json('data.rules'))->firstWhere('key', 'llm_request_error_spike');
        self::assertNotNull($errorRule);
        self::assertTrue($errorRule['supported']);
        self::assertFalse($errorRule['enabled']);

        $admin = $this->makeUser('admin');
        $this->actingAs($admin, 'sanctum')->putJson('/api/alerts/rules/llm_backend_first_output', [
            'enabled' => true,
        ])->assertOk();
        self::assertTrue((bool) DB::table('alert_rules')->where('rule_key', 'llm_backend_first_output')->value('enabled'));
    }

    public function test_acknowledgement_is_audit_metadata_and_does_not_close_incident(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174031';
        $now = CarbonImmutable::now('UTC');
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $now, 'last_seen_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $ruleId = DB::table('alert_rules')->where('rule_key', 'gpu_temperature')->value('id');
        $incidentId = DB::table('alert_incidents')->insertGetId([
            'server_id' => $serverId, 'alert_rule_id' => $ruleId, 'fingerprint' => str_repeat('a', 64),
            'entity_key' => 'gpu:GPU-test', 'severity' => 'warning', 'status' => 'active',
            'first_seen_at' => $now, 'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $admin = $this->makeUser('admin');

        $this->actingAs($admin, 'sanctum')->postJson("/api/alerts/incidents/{$incidentId}/acknowledge", ['comment' => 'Проверено'])->assertOk();
        $incident = DB::table('alert_incidents')->where('id', $incidentId)->first();
        self::assertSame('active', $incident->status);
        self::assertSame('Проверено', $incident->acknowledgement_comment);
        self::assertSame($admin->id, (int) $incident->acknowledged_by);
    }

    public function test_fresh_kernel_xid_and_aer_events_group_and_recover_after_quiet_window(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174032';
        $now = CarbonImmutable::parse('2026-12-12 12:00:00', 'UTC');
        CarbonImmutable::setTestNow($now);
        $this->seedHost($serverId, 'GPU-kernel-alert', $now, 55);
        foreach ([
            ['cursor' => 'xid_cursor', 'code' => 'nvidia.xid.79@0000:03:00', 'severity' => 'error', 'priority' => 3],
            ['cursor' => 'aer_cursor', 'code' => 'pcie.aer.corrected@0000:00:1c.0', 'severity' => 'warning', 'priority' => 4],
            ['cursor' => 'stale_cursor', 'code' => 'nvidia.xid.31@0000:03:00.1', 'severity' => 'error', 'priority' => 3, 'occurred_at' => $now->subMinutes(3)],
        ] as $event) {
            DB::table('journal_events')->insert([
                'server_id' => $serverId, 'event_key' => hash('sha256', 'kernel|'.$event['cursor']),
                'occurred_at' => $event['occurred_at'] ?? $now, 'observed_at' => $now, 'source_unit' => 'kernel',
                'priority' => $event['priority'], 'severity' => $event['severity'], 'event_code' => $event['code'],
                'message_id' => null, 'errno' => null, 'journal_cursor' => $event['cursor'],
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        Artisan::call('alerts:evaluate', ['--once' => true]);
        Artisan::call('alerts:evaluate', ['--once' => true]);
        $incidents = DB::table('alert_incidents')->orderBy('severity')->get();
        self::assertCount(2, $incidents, 'Repeated evaluator runs must group each code/BDF into one incident.');
        self::assertSame(['critical', 'warning'], $incidents->pluck('severity')->sort()->values()->all());
        $xidState = DB::table('alert_incidents as incident')
            ->join('alert_rules as rule', 'rule.id', '=', 'incident.alert_rule_id')
            ->where('rule.rule_key', 'nvidia_xid')->value('incident.source_state');
        self::assertSame('nvidia.xid.79@0000:03:00', $xidState);

        CarbonImmutable::setTestNow($now->addSeconds(121));
        Artisan::call('alerts:evaluate', ['--once' => true]);
        CarbonImmutable::setTestNow($now->addSeconds(182));
        Artisan::call('alerts:evaluate', ['--once' => true]);
        self::assertSame(2, DB::table('alert_incidents')->where('status', 'recovered')->count());
        CarbonImmutable::setTestNow();
    }

    public function test_slow_llm_first_output_alert_uses_safe_backend_timing_and_recovers(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174033';
        $now = CarbonImmutable::parse('2026-12-13 12:00:00', 'UTC');
        CarbonImmutable::setTestNow($now);
        $this->seedHost($serverId, 'GPU-request-alert', $now, 55);
        $rule = DB::table('alert_rules')->where('rule_key', 'llm_backend_first_output')->first();
        self::assertNotNull($rule);
        DB::table('alert_rules')->where('id', $rule->id)->update(['enabled' => true]);
        DB::table('llm_requests')->insert([
            'server_id' => $serverId,
            'request_id' => '223e4567-e89b-12d3-a456-426614174033',
            'model_id' => 'test-model', 'endpoint' => 'responses', 'client_source' => 'unknown',
            'status' => 'completed', 'started_at' => $now->subSeconds(70), 'finished_at' => $now,
            'http_status' => 200, 'backend_first_output_ms' => 65000, 'duration_ms' => 70000,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        Artisan::call('alerts:evaluate', ['--once' => true]);
        self::assertSame(0, DB::table('alert_incidents')->where('alert_rule_id', $rule->id)->count());

        $now = $now->addSeconds(16);
        CarbonImmutable::setTestNow($now);
        Artisan::call('alerts:evaluate', ['--once' => true]);
        $incident = DB::table('alert_incidents')->where('alert_rule_id', $rule->id)->first();
        self::assertNotNull($incident);
        self::assertSame('active', $incident->status);
        self::assertSame('request:223e4567-e89b-12d3-a456-426614174033', $incident->entity_key);
        self::assertSame(65000.0, (float) $incident->observed_value);
        self::assertSame('backend_first_output_after_gpu_lease', $incident->source_state);

        $now = $now->addSeconds(150);
        CarbonImmutable::setTestNow($now);
        Artisan::call('alerts:evaluate', ['--once' => true]);
        $now = $now->addSeconds(31);
        CarbonImmutable::setTestNow($now);
        Artisan::call('alerts:evaluate', ['--once' => true]);
        self::assertSame('recovered', DB::table('alert_incidents')->where('id', $incident->id)->value('status'));
        CarbonImmutable::setTestNow();
    }

    public function test_llm_gpu_queue_wait_alert_is_opt_in_and_recovers_after_the_request_ages_out(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174035';
        $now = CarbonImmutable::parse('2026-12-13 13:30:00', 'UTC');
        CarbonImmutable::setTestNow($now);
        $this->seedHost($serverId, 'GPU-queue-alert', $now, 55);
        $rule = DB::table('alert_rules')->where('rule_key', 'llm_gpu_queue_wait')->first();
        self::assertNotNull($rule);
        self::assertFalse((bool) $rule->enabled);
        DB::table('llm_requests')->insert([
            'server_id' => $serverId,
            'request_id' => '423e4567-e89b-12d3-a456-426614174035',
            'model_id' => 'test-model', 'endpoint' => 'responses', 'client_source' => 'unknown',
            'status' => 'completed', 'started_at' => $now->subSeconds(30), 'finished_at' => $now,
            'http_status' => 200, 'queue_wait_ms' => 25000, 'backend_first_output_ms' => 800,
            'duration_ms' => 30000, 'created_at' => $now, 'updated_at' => $now,
        ]);

        Artisan::call('alerts:evaluate', ['--once' => true]);
        self::assertSame(0, DB::table('alert_incidents')->where('alert_rule_id', $rule->id)->count());

        DB::table('alert_rules')->where('id', $rule->id)->update(['enabled' => true]);
        Artisan::call('alerts:evaluate', ['--once' => true]);
        self::assertSame(0, DB::table('alert_incidents')->where('alert_rule_id', $rule->id)->count(), 'Hold time prevents a single sample from immediately opening an incident.');

        $now = $now->addSeconds(16);
        CarbonImmutable::setTestNow($now);
        Artisan::call('alerts:evaluate', ['--once' => true]);
        $incident = DB::table('alert_incidents')->where('alert_rule_id', $rule->id)->first();
        self::assertNotNull($incident);
        self::assertSame('critical', $incident->severity);
        self::assertSame('request:423e4567-e89b-12d3-a456-426614174035', $incident->entity_key);
        self::assertSame(25000.0, (float) $incident->observed_value);
        self::assertSame('gpu_queue_wait_before_lease', $incident->source_state);

        $now = $now->addSeconds(121);
        CarbonImmutable::setTestNow($now);
        Artisan::call('alerts:evaluate', ['--once' => true]);
        $now = $now->addSeconds(31);
        CarbonImmutable::setTestNow($now);
        Artisan::call('alerts:evaluate', ['--once' => true]);
        self::assertSame('recovered', DB::table('alert_incidents')->where('id', $incident->id)->value('status'));
        CarbonImmutable::setTestNow();
    }

    public function test_llm_error_spike_aggregates_by_model_and_recovers_after_five_minute_window(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174034';
        $now = CarbonImmutable::parse('2026-12-13 13:00:00', 'UTC');
        CarbonImmutable::setTestNow($now);
        $this->seedHost($serverId, 'GPU-request-errors', $now, 55);
        $rule = DB::table('alert_rules')->where('rule_key', 'llm_request_error_spike')->first();
        self::assertNotNull($rule);
        DB::table('alert_rules')->where('id', $rule->id)->update(['enabled' => true]);
        foreach (range(1, 3) as $index) {
            DB::table('llm_requests')->insert([
                'server_id' => $serverId,
                'request_id' => sprintf('323e4567-e89b-12d3-a456-4266141740%02d', $index),
                'model_id' => 'qwen-test', 'endpoint' => 'responses', 'client_source' => 'unknown',
                'status' => 'error', 'started_at' => $now->subSeconds(10), 'finished_at' => $now,
                'http_status' => 500, 'error_code' => 'upstream_failure',
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        Artisan::call('alerts:evaluate', ['--once' => true]);
        $now = $now->addSeconds(31);
        CarbonImmutable::setTestNow($now);
        Artisan::call('alerts:evaluate', ['--once' => true]);
        $incident = DB::table('alert_incidents')->where('alert_rule_id', $rule->id)->first();
        self::assertNotNull($incident);
        self::assertSame('warning', $incident->severity);
        self::assertSame('model:qwen-test', $incident->entity_key);
        self::assertSame(3.0, (float) $incident->observed_value);

        $now = $now->addSeconds(301);
        CarbonImmutable::setTestNow($now);
        Artisan::call('alerts:evaluate', ['--once' => true]);
        $now = $now->addSeconds(61);
        CarbonImmutable::setTestNow($now);
        Artisan::call('alerts:evaluate', ['--once' => true]);
        self::assertSame('recovered', DB::table('alert_incidents')->where('id', $incident->id)->value('status'));
        CarbonImmutable::setTestNow();
    }

    public function test_normalized_cuda_oom_opens_critical_incident_and_recovers(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174035';
        $now = CarbonImmutable::parse('2026-12-15 01:00:00', 'UTC');
        CarbonImmutable::setTestNow($now);
        $this->seedHost($serverId, 'GPU-cuda-oom', $now, 55);
        $rule = DB::table('alert_rules')->where('rule_key', 'cuda_oom')->first();
        self::assertNotNull($rule);
        self::assertTrue((bool) $rule->enabled);
        self::assertTrue((bool) $rule->supported);
        DB::table('llm_requests')->insert([
            'server_id' => $serverId,
            'request_id' => '423e4567-e89b-12d3-a456-426614174035',
            'model_id' => 'qwen-test', 'endpoint' => 'responses', 'client_source' => 'unknown',
            'status' => 'error', 'started_at' => $now->subSeconds(3), 'finished_at' => $now,
            'http_status' => 500, 'error_code' => 'cuda_oom',
            'created_at' => $now, 'updated_at' => $now,
        ]);

        Artisan::call('alerts:evaluate', ['--once' => true]);
        $incident = DB::table('alert_incidents')->where('alert_rule_id', $rule->id)->first();
        self::assertNotNull($incident);
        self::assertSame('critical', $incident->severity);
        self::assertSame('model:qwen-test', $incident->entity_key);
        self::assertSame('normalized_cuda_oom', $incident->source_state);

        $now = $now->addSeconds(301);
        CarbonImmutable::setTestNow($now);
        Artisan::call('alerts:evaluate', ['--once' => true]);
        $now = $now->addSeconds(61);
        CarbonImmutable::setTestNow($now);
        Artisan::call('alerts:evaluate', ['--once' => true]);
        self::assertSame('recovered', DB::table('alert_incidents')->where('id', $incident->id)->value('status'));
        CarbonImmutable::setTestNow();
    }

    public function test_host_oom_kill_counter_increase_opens_and_recovers_an_incident(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174033';
        $now = CarbonImmutable::parse('2026-12-13 12:00:00', 'UTC');
        CarbonImmutable::setTestNow($now);
        $this->seedHost($serverId, 'GPU-host-oom-alert', $now, 55);
        DB::table('system_samples')->where('server_id', $serverId)->update(['oom_kill_total' => 2]);

        Artisan::call('alerts:evaluate', ['--once' => true]);
        self::assertSame(0, DB::table('alert_incidents')->where('entity_key', 'server')->count(), 'Initial OOM counter establishes a baseline only.');

        $now = $now->addSeconds(20);
        DB::table('telemetry_servers')->where('id', $serverId)->update(['last_seen_at' => $now, 'updated_at' => $now]);
        DB::table('system_samples')->insert([
            'server_id' => $serverId, 'sampled_at' => $now, 'oom_kill_total' => 3,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        CarbonImmutable::setTestNow($now);
        Artisan::call('alerts:evaluate', ['--once' => true]);
        Artisan::call('alerts:evaluate', ['--once' => true]);
        self::assertSame(1, DB::table('alert_incidents')->where('entity_key', 'server')->where('status', 'active')->count());
        self::assertSame('new_oom_kills=1', DB::table('alert_incidents')->where('entity_key', 'server')->value('source_state'));

        $now = $now->addSeconds(61);
        DB::table('telemetry_servers')->where('id', $serverId)->update(['last_seen_at' => $now, 'updated_at' => $now]);
        DB::table('system_samples')->insert([
            'server_id' => $serverId, 'sampled_at' => $now, 'oom_kill_total' => 3,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        CarbonImmutable::setTestNow($now);
        Artisan::call('alerts:evaluate', ['--once' => true]);
        self::assertSame(1, DB::table('alert_incidents')->where('entity_key', 'server')->where('status', 'recovered')->count());
        CarbonImmutable::setTestNow();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function seedHost(string $serverId, string $gpuUuid, CarbonImmutable $at, int $temperature): void
    {
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $at, 'last_seen_at' => $at,
            'created_at' => $at, 'updated_at' => $at,
        ]);
        DB::table('gpu_inventory')->insert([
            'server_id' => $serverId, 'gpu_uuid' => $gpuUuid, 'gpu_index' => 0, 'name' => 'Test GPU',
            'first_seen_at' => $at, 'last_seen_at' => $at, 'created_at' => $at, 'updated_at' => $at,
        ]);
        $this->addGpuSample($serverId, $gpuUuid, $at, $temperature);
        DB::table('system_samples')->insert([
            'server_id' => $serverId, 'sampled_at' => $at, 'memory_total_bytes' => 16_000_000_000,
            'memory_available_bytes' => 8_000_000_000, 'swap_total_bytes' => 0, 'swap_used_bytes' => 0,
            'oom_kill_total' => 0,
            'ai_disk_free_bytes' => 60_000_000_000, 'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    private function addGpuSample(string $serverId, string $gpuUuid, CarbonImmutable $at, int $temperature): void
    {
        DB::table('telemetry_servers')->where('id', $serverId)->update(['last_seen_at' => $at, 'updated_at' => $at]);
        DB::table('gpu_samples')->insert([
            'server_id' => $serverId, 'gpu_uuid' => $gpuUuid, 'sampled_at' => $at,
            'temperature_c' => $temperature, 'memory_total_bytes' => 8_000_000_000,
            'memory_used_bytes' => 6_000_000_000, 'memory_free_bytes' => 2_000_000_000,
            'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    private function makeUser(string $role): User
    {
        $now = now('UTC');
        $id = DB::table('users')->insertGetId([
            'name' => 'Test account', 'email' => "{$role}@example.test", 'password' => Hash::make('test-password'),
            'role' => $role, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return User::query()->findOrFail($id);
    }
}
