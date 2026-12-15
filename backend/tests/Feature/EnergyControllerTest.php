<?php

namespace Tests\Feature;

use App\Http\Controllers\EnergyController;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EnergyControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public function test_short_range_integrates_only_adjacent_measured_power_samples(): void
    {
        [$serverId, $gpuUuid, $now] = $this->seedGpu();
        foreach ([[-10, 100], [-5, 200], [0, 100]] as [$offset, $power]) {
            $at = $now->addSeconds($offset)->format('Y-m-d H:i:s.u');
            DB::table('gpu_samples')->insert([
                'server_id' => $serverId, 'gpu_uuid' => $gpuUuid, 'sampled_at' => $at,
                'power_usage_watts' => $power, 'created_at' => $at, 'updated_at' => $at,
            ]);
        }

        $request = Request::create('/api/telemetry/energy/history', 'GET', [
            'from' => $now->subSeconds(15)->toIso8601String(), 'to' => $now->addSeconds(5)->toIso8601String(),
        ]);
        $response = (new EnergyController)->history($request)->getData(true);
        $data = $response['data'];

        self::assertEqualsWithDelta(0.416667, $data['summary']['gpu_energy_wh'], 0.00001);
        self::assertEquals(10, $data['summary']['measured_coverage_seconds']);
        self::assertEquals(150, $data['gpus'][0]['average_measured_power_watts']);
        self::assertSame('gpu_only', $response['meta']['power_scope']);
        self::assertEqualsWithDelta(0.416667, array_sum(array_column($data['series'], 'energy_wh')), 0.00001);
    }

    public function test_short_range_clips_interpolated_sample_pairs_to_arbitrary_period_edges(): void
    {
        [$serverId, $gpuUuid, $now] = $this->seedGpu();
        foreach ([[-10, 100], [-5, 200], [0, 100]] as [$offset, $power]) {
            $at = $now->addSeconds($offset)->format('Y-m-d H:i:s.u');
            DB::table('gpu_samples')->insert([
                'server_id' => $serverId, 'gpu_uuid' => $gpuUuid, 'sampled_at' => $at,
                'power_usage_watts' => $power, 'created_at' => $at, 'updated_at' => $at,
            ]);
        }

        $response = (new EnergyController)->history(Request::create('/api/telemetry/energy/history', 'GET', [
            'from' => $now->subSeconds(7)->toIso8601String(), 'to' => $now->subSeconds(2)->toIso8601String(),
        ]))->getData(true);

        self::assertEqualsWithDelta(870 / 3600, $response['data']['summary']['gpu_energy_wh'], 0.00001);
        self::assertEquals(5.0, $response['data']['summary']['measured_coverage_seconds']);
        self::assertEquals(174.0, $response['data']['summary']['average_measured_gpu_power_watts']);
    }

    public function test_range_inside_a_long_sample_gap_remains_uncovered(): void
    {
        [$serverId, $gpuUuid, $now] = $this->seedGpu();
        foreach ([[-20, 100], [10, 200]] as [$offset, $power]) {
            $at = $now->addSeconds($offset)->format('Y-m-d H:i:s.u');
            DB::table('gpu_samples')->insert([
                'server_id' => $serverId, 'gpu_uuid' => $gpuUuid, 'sampled_at' => $at,
                'power_usage_watts' => $power, 'created_at' => $at, 'updated_at' => $at,
            ]);
        }

        $response = (new EnergyController)->history(Request::create('/api/telemetry/energy/history', 'GET', [
            'from' => $now->subSeconds(5)->toIso8601String(), 'to' => $now->toIso8601String(),
        ]))->getData(true);

        self::assertNull($response['data']['summary']['gpu_energy_wh']);
        self::assertEquals(0, $response['data']['summary']['measured_coverage_seconds']);
        self::assertEquals(5, $response['data']['gpus'][0]['gap_seconds']);
        self::assertNull($response['data']['series'][0]['energy_wh']);
    }

    public function test_raw_energy_is_split_at_forwarding_and_completion_times_without_adding_queue_twice(): void
    {
        [$serverId, $gpuUuid, $now] = $this->seedGpu();
        foreach ([[-10, 100], [-5, 200], [0, 100]] as [$offset, $power]) {
            $at = $now->addSeconds($offset)->format('Y-m-d H:i:s.u');
            DB::table('gpu_samples')->insert([
                'server_id' => $serverId, 'gpu_uuid' => $gpuUuid, 'sampled_at' => $at,
                'power_usage_watts' => $power, 'created_at' => $at, 'updated_at' => $at,
            ]);
        }
        $startedAt = $now->subSeconds(8)->format('Y-m-d H:i:s.u');
        $finishedAt = $now->subSeconds(2)->format('Y-m-d H:i:s.u');
        DB::table('llm_requests')->insert([
            'server_id' => $serverId, 'request_id' => '123e4567-e89b-12d3-a456-426614174099',
            'endpoint' => 'chat_completions', 'client_source' => 'opencode', 'status' => 'completed',
            'started_at' => $startedAt, 'finished_at' => $finishedAt, 'queue_wait_ms' => 3000,
            'completion_tokens' => 60, 'created_at' => $startedAt, 'updated_at' => $finishedAt,
        ]);
        $partialStart = $now->addSecond()->format('Y-m-d H:i:s.u');
        $partialFinish = $now->addSeconds(10)->format('Y-m-d H:i:s.u');
        DB::table('llm_requests')->insert([
            'server_id' => $serverId, 'request_id' => '123e4567-e89b-12d3-a456-426614174100',
            'endpoint' => 'chat_completions', 'client_source' => 'opencode', 'status' => 'completed',
            'started_at' => $partialStart, 'finished_at' => $partialFinish, 'queue_wait_ms' => 0,
            'completion_tokens' => 99, 'created_at' => $partialStart, 'updated_at' => $partialFinish,
        ]);

        $response = (new EnergyController)->history(Request::create('/api/telemetry/energy/history', 'GET', [
            'from' => $now->subSeconds(15)->toIso8601String(), 'to' => $now->addSeconds(5)->toIso8601String(),
        ]))->getData(true);

        self::assertSame('request_overlap_after_gpu_lease; outside_attributed_energy_is_not_idle', $response['meta']['activity_attribution']);
        self::assertEqualsWithDelta(0.25, $response['data']['summary']['llm_request_energy_wh'], 0.00001);
        self::assertEqualsWithDelta(0.166667, $response['data']['summary']['outside_attributed_llm_energy_wh'], 0.00001);
        self::assertEquals(10, $response['data']['summary']['llm_activity_coverage_gpu_seconds']);
        self::assertSame(60, $response['meta']['activity_resolution_seconds']);
        self::assertSame(60, $response['data']['summary']['measured_output_tokens']);
        self::assertEqualsWithDelta(240, $response['data']['summary']['output_tokens_per_llm_gpu_wh'], 0.01);
    }

    public function test_multi_hour_history_uses_minute_rollups_and_request_overlap_estimate(): void
    {
        [$serverId, $gpuUuid, $now] = $this->seedGpu();
        $bucket = $now->subMinute()->startOfMinute();
        $bucketAt = $bucket->format('Y-m-d H:i:s');
        DB::table('telemetry_rollups')->insert([
            'server_id' => $serverId, 'source' => 'gpu', 'entity_id' => $gpuUuid,
            'bucket_seconds' => 60, 'bucket_at' => $bucketAt, 'sample_count' => 12,
            'metrics' => json_encode(['power_usage_watts' => ['count' => 12, 'sum' => 1200, 'min' => 90, 'max' => 110]]),
            'created_at' => $bucketAt, 'updated_at' => $bucketAt,
        ]);
        $partialBucketAt = $bucket->subMinute()->format('Y-m-d H:i:s');
        DB::table('telemetry_rollups')->insert([
            'server_id' => $serverId, 'source' => 'gpu', 'entity_id' => $gpuUuid,
            'bucket_seconds' => 60, 'bucket_at' => $partialBucketAt, 'sample_count' => 6,
            'metrics' => json_encode(['power_usage_watts' => ['count' => 6, 'sum' => 600, 'min' => 90, 'max' => 110]]),
            'created_at' => $partialBucketAt, 'updated_at' => $partialBucketAt,
        ]);
        $startedAt = $bucket->addSeconds(20)->format('Y-m-d H:i:s.u');
        $finishedAt = $bucket->addSeconds(40)->format('Y-m-d H:i:s.u');
        DB::table('llm_requests')->insert([
            'server_id' => $serverId, 'request_id' => '123e4567-e89b-12d3-a456-426614174105',
            'endpoint' => 'chat_completions', 'client_source' => 'opencode', 'status' => 'completed',
            'started_at' => $startedAt, 'finished_at' => $finishedAt, 'queue_wait_ms' => 3000,
            'completion_tokens' => 60, 'created_at' => $startedAt, 'updated_at' => $finishedAt,
        ]);

        $response = (new EnergyController)->history(Request::create('/api/telemetry/energy/history', 'GET', [
            'from' => $now->subHours(2)->toIso8601String(), 'to' => $now->toIso8601String(),
        ]))->getData(true);

        self::assertSame('sample_weighted_rollup', $response['meta']['method']);
        self::assertSame(60, $response['meta']['resolution_seconds']);
        self::assertSame('request_overlap_after_gpu_lease; outside_attributed_energy_is_not_idle', $response['meta']['activity_attribution']);
        self::assertSame(60, $response['meta']['activity_resolution_seconds']);
        self::assertEqualsWithDelta(0.555556, $response['data']['summary']['llm_request_energy_wh'], 0.00001);
        self::assertEqualsWithDelta(1.111111, $response['data']['summary']['outside_attributed_llm_energy_wh'], 0.00001);
        self::assertSame(60, $response['data']['summary']['measured_output_tokens']);
        $partialPoint = collect($response['data']['series'])->firstWhere('sampled_at', $bucket->subMinute()->toIso8601String());
        self::assertNotNull($partialPoint);
        self::assertNull($partialPoint['llm_request_energy_wh']);
    }

    public function test_overlapping_llm_requests_do_not_double_count_attributed_gpu_energy(): void
    {
        [$serverId, $gpuUuid, $now] = $this->seedGpu();
        foreach ([[-10, 100], [-5, 200], [0, 100]] as [$offset, $power]) {
            $at = $now->addSeconds($offset)->format('Y-m-d H:i:s.u');
            DB::table('gpu_samples')->insert([
                'server_id' => $serverId, 'gpu_uuid' => $gpuUuid, 'sampled_at' => $at,
                'power_usage_watts' => $power, 'created_at' => $at, 'updated_at' => $at,
            ]);
        }

        foreach ([
            ['123e4567-e89b-12d3-a456-426614174102', -8, -1, 60],
            ['123e4567-e89b-12d3-a456-426614174103', -6, -3, 40],
        ] as [$requestId, $startOffset, $finishOffset, $tokens]) {
            $startedAt = $now->addSeconds($startOffset)->format('Y-m-d H:i:s.u');
            $finishedAt = $now->addSeconds($finishOffset)->format('Y-m-d H:i:s.u');
            DB::table('llm_requests')->insert([
                'server_id' => $serverId, 'request_id' => $requestId,
                'endpoint' => 'chat_completions', 'client_source' => 'opencode', 'status' => 'completed',
                'started_at' => $startedAt, 'finished_at' => $finishedAt, 'queue_wait_ms' => 0,
                'completion_tokens' => $tokens, 'created_at' => $startedAt, 'updated_at' => $finishedAt,
            ]);
        }

        $response = (new EnergyController)->history(Request::create('/api/telemetry/energy/history', 'GET', [
            'from' => $now->subSeconds(15)->toIso8601String(), 'to' => $now->addSeconds(5)->toIso8601String(),
        ]))->getData(true);

        // The union of request windows is [-8s,-1s]; the overlap [-6s,-3s] is counted once.
        // Energy is allocated proportionally within each measured sample interval.
        self::assertEqualsWithDelta(0.291667, $response['data']['summary']['llm_request_energy_wh'], 0.00001);
        self::assertEqualsWithDelta(0.416667, $response['data']['summary']['gpu_energy_wh'], 0.00001);
        self::assertLessThanOrEqual($response['data']['summary']['gpu_energy_wh'], $response['data']['summary']['llm_request_energy_wh']);
        self::assertSame(100, $response['data']['summary']['measured_output_tokens']);
    }

    public function test_unfinished_request_is_not_extended_to_the_end_of_the_selected_period(): void
    {
        [$serverId, $gpuUuid, $now] = $this->seedGpu();
        foreach ([[-10, 100], [-5, 200], [0, 100]] as [$offset, $power]) {
            $at = $now->addSeconds($offset)->format('Y-m-d H:i:s.u');
            DB::table('gpu_samples')->insert([
                'server_id' => $serverId, 'gpu_uuid' => $gpuUuid, 'sampled_at' => $at,
                'power_usage_watts' => $power, 'created_at' => $at, 'updated_at' => $at,
            ]);
        }
        $startedAt = $now->subSeconds(8)->format('Y-m-d H:i:s.u');
        DB::table('llm_requests')->insert([
            'server_id' => $serverId, 'request_id' => '123e4567-e89b-12d3-a456-426614174104',
            'endpoint' => 'chat_completions', 'client_source' => 'opencode', 'status' => 'in_progress',
            'started_at' => $startedAt, 'finished_at' => null, 'queue_wait_ms' => 0,
            'completion_tokens' => null, 'created_at' => $startedAt, 'updated_at' => $startedAt,
        ]);

        $response = (new EnergyController)->history(Request::create('/api/telemetry/energy/history', 'GET', [
            'from' => $now->subSeconds(15)->toIso8601String(), 'to' => $now->addSeconds(5)->toIso8601String(),
        ]))->getData(true);

        self::assertEqualsWithDelta(0.416667, $response['data']['summary']['outside_attributed_llm_energy_wh'], 0.00001);
        self::assertEquals(0.0, $response['data']['summary']['llm_request_energy_wh']);
        self::assertNull($response['data']['summary']['measured_output_tokens']);
        self::assertNull($response['data']['summary']['output_tokens_per_llm_gpu_wh']);
    }

    public function test_raw_energy_without_attributable_request_timing_is_not_called_idle(): void
    {
        [$serverId, $gpuUuid, $now] = $this->seedGpu();
        foreach ([[-10, 100], [-5, 200], [0, 100]] as [$offset, $power]) {
            $at = $now->addSeconds($offset)->format('Y-m-d H:i:s.u');
            DB::table('gpu_samples')->insert([
                'server_id' => $serverId, 'gpu_uuid' => $gpuUuid, 'sampled_at' => $at,
                'power_usage_watts' => $power, 'created_at' => $at, 'updated_at' => $at,
            ]);
        }
        $startedAt = $now->subSeconds(8)->format('Y-m-d H:i:s.u');
        $finishedAt = $now->subSeconds(2)->format('Y-m-d H:i:s.u');
        DB::table('llm_requests')->insert([
            'server_id' => $serverId, 'request_id' => '123e4567-e89b-12d3-a456-426614174101',
            'endpoint' => 'chat_completions', 'client_source' => 'opencode', 'status' => 'completed',
            'started_at' => $startedAt, 'finished_at' => $finishedAt, 'queue_wait_ms' => null,
            'completion_tokens' => 60, 'created_at' => $startedAt, 'updated_at' => $finishedAt,
        ]);

        $response = (new EnergyController)->history(Request::create('/api/telemetry/energy/history', 'GET', [
            'from' => $now->subSeconds(15)->toIso8601String(), 'to' => $now->addSeconds(5)->toIso8601String(),
        ]))->getData(true);

        self::assertEquals(0, $response['data']['summary']['llm_request_energy_wh']);
        self::assertEqualsWithDelta(0.416667, $response['data']['summary']['outside_attributed_llm_energy_wh'], 0.00001);
        self::assertNull($response['data']['summary']['output_tokens_per_llm_gpu_wh']);
        self::assertSame('request_overlap_after_gpu_lease; outside_attributed_energy_is_not_idle', $response['meta']['activity_attribution']);
    }

    public function test_long_range_attributes_complete_measured_rollups_to_request_overlap(): void
    {
        [$serverId, $gpuUuid, $now] = $this->seedGpu();
        $from = $now->subHours(31)->startOfHour();
        $to = $now->startOfHour();
        $bucket = $from->addMinutes(15);
        DB::table('telemetry_rollups')->insert([
            'server_id' => $serverId, 'source' => 'gpu', 'entity_id' => $gpuUuid,
            'bucket_seconds' => 900, 'bucket_at' => $bucket->format('Y-m-d H:i:s'), 'sample_count' => 180,
            'metrics' => json_encode(['power_usage_watts' => ['count' => 180, 'sum' => 18000, 'min' => 90, 'max' => 110]]),
            'created_at' => $now->format('Y-m-d H:i:s.u'), 'updated_at' => $now->format('Y-m-d H:i:s.u'),
        ]);
        $startedAt = $bucket->addMinutes(5)->format('Y-m-d H:i:s.u');
        $finishedAt = $bucket->addMinutes(10)->format('Y-m-d H:i:s.u');
        DB::table('llm_requests')->insert([
            'server_id' => $serverId, 'request_id' => '123e4567-e89b-12d3-a456-426614174105',
            'endpoint' => 'chat_completions', 'client_source' => 'opencode', 'status' => 'completed',
            'started_at' => $startedAt, 'finished_at' => $finishedAt, 'queue_wait_ms' => 0,
            'completion_tokens' => 60, 'created_at' => $startedAt, 'updated_at' => $finishedAt,
        ]);
        $request = Request::create('/api/telemetry/energy/history', 'GET', ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String()]);

        $response = (new EnergyController)->history($request)->getData(true);

        self::assertSame('sample_weighted_rollup', $response['meta']['method']);
        self::assertSame('measured_rollup_energy_prorated_by_request_overlap', $response['meta']['activity_method']);
        self::assertNull($response['meta']['activity_unavailable_reason']);
        self::assertEqualsWithDelta(8.333333, $response['data']['summary']['llm_request_energy_wh'], 0.00001);
        self::assertEqualsWithDelta(16.666667, $response['data']['summary']['outside_attributed_llm_energy_wh'], 0.00001);
        self::assertEqualsWithDelta(8.333333, $response['data']['series'][0]['llm_request_energy_wh'], 0.00001);
        self::assertSame(900, $response['meta']['resolution_seconds']);
        self::assertEqualsWithDelta(25.0, $response['data']['summary']['gpu_energy_wh'], 0.00001);
        self::assertEquals(900, $response['data']['summary']['measured_coverage_seconds']);
        self::assertSame($gpuUuid, $response['data']['gpus'][0]['gpu_uuid']);
    }

    public function test_activity_attribution_is_disabled_with_an_explicit_reason_beyond_seven_days(): void
    {
        [$serverId, $gpuUuid, $now] = $this->seedGpu();
        $from = $now->subDays(10)->startOfDay();
        $to = $now->startOfDay();
        $bucket = $from->addDay();
        DB::table('telemetry_rollups')->insert([
            'server_id' => $serverId, 'source' => 'gpu', 'entity_id' => $gpuUuid,
            'bucket_seconds' => 3600, 'bucket_at' => $bucket->format('Y-m-d H:i:s'), 'sample_count' => 720,
            'metrics' => json_encode(['power_usage_watts' => ['count' => 720, 'sum' => 72000, 'min' => 90, 'max' => 110]]),
            'created_at' => $now->format('Y-m-d H:i:s.u'), 'updated_at' => $now->format('Y-m-d H:i:s.u'),
        ]);
        $request = Request::create('/api/telemetry/energy/history', 'GET', ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String()]);

        $response = (new EnergyController)->history($request)->getData(true);

        self::assertSame('unavailable_beyond_on_demand_attribution_range', $response['meta']['activity_attribution']);
        self::assertSame('range_exceeds_on_demand_attribution_limit', $response['meta']['activity_unavailable_reason']);
        self::assertSame(7 * 86400, $response['meta']['activity_max_range_seconds']);
        self::assertNull($response['data']['summary']['llm_request_energy_wh']);
        self::assertEqualsWithDelta(100.0, $response['data']['summary']['gpu_energy_wh'], 0.00001);
    }

    public function test_missing_power_produces_null_energy_and_full_uncovered_interval(): void
    {
        [$serverId, $gpuUuid, $now] = $this->seedGpu();
        $at = $now->format('Y-m-d H:i:s.u');
        DB::table('gpu_samples')->insert([
            'server_id' => $serverId, 'gpu_uuid' => $gpuUuid, 'sampled_at' => $at,
            'power_usage_watts' => null, 'created_at' => $at, 'updated_at' => $at,
        ]);
        $request = Request::create('/api/telemetry/energy/history', 'GET', [
            'from' => $now->subSeconds(30)->toIso8601String(), 'to' => $now->toIso8601String(),
        ]);

        $response = (new EnergyController)->history($request)->getData(true);

        self::assertSame('no_power_samples', $response['meta']['data_availability']);
        self::assertNull($response['data']['summary']['gpu_energy_kwh']);
        self::assertNull($response['data']['summary']['average_measured_gpu_power_watts']);
        self::assertEquals(30, $response['data']['gpus'][0]['gap_seconds']);
    }

    public function test_tariff_and_currency_are_persisted_in_scoped_settings(): void
    {
        $admin = User::create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'admin']);
        $response = $this->actingAs($admin)->putJson('/api/telemetry/energy/settings', [
            'tariff_per_kwh' => 6.75, 'currency' => 'RUB',
        ])->assertOk()->json();

        self::assertSame(6.75, $response['data']['tariff_per_kwh']);
        self::assertSame('RUB', $response['data']['currency']);
        self::assertSame('6.75', DB::table('settings')->where('key', 'energy_tariff_per_kwh')->value('value'));
        self::assertSame('"RUB"', DB::table('settings')->where('key', 'energy_currency')->value('value'));
    }

    public function test_only_administrators_can_change_global_energy_tariff(): void
    {
        $user = User::create(['name' => 'User', 'email' => 'user@example.test', 'password' => 'password', 'role' => 'user']);

        $this->actingAs($user)->putJson('/api/telemetry/energy/settings', [
            'tariff_per_kwh' => 6.75, 'currency' => 'RUB',
        ])->assertForbidden()->assertJsonPath('error', 'Требуются права администратора.');

        self::assertSame(0, DB::table('settings')->count());
    }

    private function seedGpu(): array
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174000';
        $gpuUuid = 'GPU-test-energy';
        $now = CarbonImmutable::now('UTC')->startOfSecond();
        $at = $now->format('Y-m-d H:i:s.u');
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $at,
            'last_seen_at' => $at, 'created_at' => $at, 'updated_at' => $at,
        ]);
        DB::table('gpu_inventory')->insert([
            'server_id' => $serverId, 'gpu_uuid' => $gpuUuid, 'gpu_index' => 0, 'name' => 'Test GPU',
            'first_seen_at' => $at, 'last_seen_at' => $at, 'created_at' => $at, 'updated_at' => $at,
        ]);

        return [$serverId, $gpuUuid, $now];
    }
}
