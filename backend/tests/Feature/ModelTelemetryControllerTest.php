<?php

namespace Tests\Feature;

use App\Console\Commands\CollectTelemetryCommand;
use App\Http\Controllers\ModelTelemetryController;
use App\Http\Controllers\TelemetryController;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ModelTelemetryControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public function test_model_catalog_exposes_safe_configuration_and_latest_runtime_snapshot(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174000';
        $at = CarbonImmutable::now('UTC')->subSeconds(15)->format('Y-m-d H:i:s.u');
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $at,
            'last_seen_at' => $at, 'created_at' => $at, 'updated_at' => $at,
        ]);
        DB::table('model_inventory')->insert([
            'server_id' => $serverId, 'model_id' => 'qwen-test', 'display_name' => 'Qwen Test',
            'status' => 'loaded', 'source_state' => 'loaded', 'model_path' => '/srv/models/test.gguf',
            'context_configured' => 131072, 'context_length_catalog' => 262144, 'native_context' => 1048576,
            'parameter_count' => 56376690560, 'model_size_bytes' => 54131170816, 'quantization' => 'Q6_K',
            'catalog_metadata' => json_encode(['metadata_source' => 'llama.cpp /v1/models meta', 'input_modalities' => ['text']]),
            'max_output_configured' => 4096, 'batch_size' => 128,
            'ubatch_size' => 64, 'parallel_slots' => 1,
            'configuration' => json_encode(['context_configured' => 131072, 'devices' => ['CUDA0']]),
            'first_seen_at' => $at, 'last_seen_at' => $at, 'created_at' => $at, 'updated_at' => $at,
        ]);
        DB::table('model_runtime_samples')->insert([
            'server_id' => $serverId, 'model_id' => 'qwen-test', 'sampled_at' => $at, 'status' => 'loaded',
            'active_slots' => 0, 'context_per_slot' => 131072, 'prompt_tokens_total' => 400,
            'active_prompt_tokens' => 15, 'active_prompt_tokens_processed' => 12, 'active_prompt_tokens_cached' => 3,
            'active_decode_tokens' => 5, 'active_output_budget_tokens' => 256,
            'prompt_tokens_cached_total' => 20, 'decode_tokens_total' => 80,
            'requests_processing' => 0, 'requests_deferred' => 0,
            'created_at' => $at, 'updated_at' => $at,
        ]);
        $observedAt = CarbonImmutable::parse($at, 'UTC')->subSeconds(5)->format('Y-m-d H:i:s.u');
        DB::table('model_lifecycle_events')->insert([
            [
                'server_id' => $serverId, 'model_id' => 'qwen-test', 'event_key' => str_repeat('a', 64),
                'event_type' => 'discovered', 'from_status' => null, 'to_status' => 'queued',
                'observed_at' => CarbonImmutable::parse($observedAt, 'UTC')->subSeconds(10)->format('Y-m-d H:i:s.u'),
                'source' => 'llama-router', 'created_at' => $at, 'updated_at' => $at,
            ],
            [
                'server_id' => $serverId, 'model_id' => 'qwen-test', 'event_key' => str_repeat('b', 64),
                'event_type' => 'status_changed', 'from_status' => 'queued', 'to_status' => 'loaded',
                'observed_at' => $observedAt, 'source' => 'llama-router', 'created_at' => $at, 'updated_at' => $at,
            ],
        ]);

        $response = (new ModelTelemetryController)->index()->getData(true);
        self::assertTrue($response['success']);
        self::assertCount(1, $response['data']);
        self::assertSame('loaded', $response['data'][0]['status']);
        self::assertSame(131072, $response['data'][0]['context_per_slot']);
        self::assertSame(400, $response['data'][0]['prompt_tokens_total']);
        self::assertSame(15, $response['data'][0]['active_prompt_tokens']);
        self::assertSame(12, $response['data'][0]['active_prompt_tokens_processed']);
        self::assertSame(3, $response['data'][0]['active_prompt_tokens_cached']);
        self::assertSame(5, $response['data'][0]['active_decode_tokens']);
        self::assertSame(256, $response['data'][0]['active_output_budget_tokens']);
        self::assertSame(['context_configured' => 131072, 'devices' => ['CUDA0']], $response['data'][0]['configuration']);
        self::assertSame(262144, $response['data'][0]['context_length_catalog']);
        self::assertSame(1048576, $response['data'][0]['native_context']);
        self::assertSame(56376690560, $response['data'][0]['parameter_count']);
        self::assertSame('Q6_K', $response['data'][0]['quantization']);
        self::assertSame('llama.cpp /v1/models meta', $response['data'][0]['catalog_metadata']['metadata_source']);
        self::assertSame('status_changed', $response['data'][0]['latest_lifecycle_event_type']);
        self::assertSame('queued', $response['data'][0]['latest_lifecycle_from_status']);
        self::assertSame('loaded', $response['data'][0]['latest_lifecycle_to_status']);
        self::assertSame($observedAt, $response['data'][0]['latest_lifecycle_observed_at']);
    }

    public function test_model_history_uses_counter_delta_rollups_for_wide_periods(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174000';
        $now = CarbonImmutable::now('UTC');
        $at = $now->subHours(2)->startOfMinute();
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $at,
            'last_seen_at' => $now, 'created_at' => $at, 'updated_at' => $now,
        ]);
        DB::table('model_inventory')->insert([
            'server_id' => $serverId, 'model_id' => 'qwen-test', 'display_name' => 'Qwen Test', 'status' => 'loaded',
            'first_seen_at' => $at, 'last_seen_at' => $now, 'created_at' => $at, 'updated_at' => $now,
        ]);
        $times = [$at->addSeconds(5), $at->addSeconds(20), $at->addSeconds(35), $at->addSeconds(50)];
        $statuses = ['loaded', 'loaded', 'unloaded', 'loading'];
        foreach ([100, 110, 120, 130] as $index => $tokens) {
            $sampleAt = $times[$index]->format('Y-m-d H:i:s.u');
            DB::table('model_runtime_samples')->insert([
                'server_id' => $serverId, 'model_id' => 'qwen-test', 'sampled_at' => $sampleAt, 'status' => $statuses[$index],
                'active_slots' => 0, 'context_per_slot' => 131072, 'prompt_tokens_total' => $tokens,
                'active_prompt_tokens' => 10 * ($index + 1), 'active_prompt_tokens_processed' => 8 * ($index + 1),
                'active_prompt_tokens_cached' => 2 * ($index + 1), 'active_decode_tokens' => 4 * $index,
                'active_output_budget_tokens' => 256,
                'prompt_tokens_cached_total' => 0, 'decode_tokens_total' => 0,
                'created_at' => $sampleAt, 'updated_at' => $sampleAt,
            ]);
        }
        $freshAt = $now->format('Y-m-d H:i:s.u');
        DB::table('system_samples')->insert([
            'server_id' => $serverId, 'sampled_at' => $freshAt, 'ai_disk_free_bytes' => 50_000_000_000,
            'created_at' => $freshAt, 'updated_at' => $freshAt,
        ]);
        self::assertSame(0, Artisan::call('telemetry:aggregate'));

        $request = Request::create('/api/models/qwen-test/history', 'GET', [
            'from' => $now->subHours(3)->toIso8601String(), 'to' => $now->toIso8601String(),
        ]);
        $response = (new TelemetryController)->modelRuntimeHistory($request, 'qwen-test')->getData(true);

        self::assertSame('rollup', $response['meta']['aggregation']);
        self::assertMatchesRegularExpression('/\+00:00$/', $response['data'][0]['sampled_at'], 'Wide-range rollups are ISO 8601 UTC and carry an explicit offset.');
        self::assertSame('qwen-test', $response['data'][0]['model_id']);
        self::assertEquals(0.0, $response['data'][0]['active_slots']);
        self::assertEquals(25.0, $response['data'][0]['active_prompt_tokens']);
        self::assertEquals(20.0, $response['data'][0]['active_prompt_tokens_processed']);
        self::assertEquals(30.0, $response['data'][0]['prompt_tokens_total_delta']);
        self::assertArrayHasKey('decode_tokens_total_delta', $response['data'][0]);
        self::assertEquals(0.0, $response['data'][0]['decode_tokens_total_delta']);
        self::assertNull($response['data'][0]['decode_seconds_total_delta']);
        self::assertSame(['loaded' => 2, 'unloaded' => 1, 'loading' => 1], (array) $response['data'][0]['status_observations']);
        self::assertSame(4, $response['data'][0]['status_observation_count']);
    }

    public function test_collector_persists_only_allowlisted_active_slot_counters(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174041';
        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $now,
            'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $command = new CollectTelemetryCommand;
        $persist = new \ReflectionMethod($command, 'persistModels');
        $persist->setAccessible(true);
        $persist->invoke($command, [
            'server_id' => $serverId, 'sampled_at' => $now,
            'data' => [[
                'model_id' => 'qwen-test', 'display_name' => 'Qwen Test', 'status' => 'loaded',
                'configuration' => [], 'catalog_metadata' => [
                    'context_length_catalog' => 262144, 'native_context' => 1048576,
                    'parameter_count' => 56376690560, 'model_size_bytes' => 54131170816,
                    'quantization' => 'Q6_K', 'metadata_source' => 'llama.cpp /v1/models meta',
                    'input_modalities' => ['text'], 'output_modalities' => ['text'],
                    'private_raw' => 'must-not-persist',
                ],
                'sample' => [
                    'active_slots' => 1, 'context_per_slot' => 131072, 'active_prompt_tokens' => 9000,
                    'active_prompt_tokens_processed' => 8600, 'active_prompt_tokens_cached' => 400,
                    'active_decode_tokens' => 120, 'active_output_budget_tokens' => 4096,
                    'prompt_tokens_total' => 9000, 'prompt_tokens_cached_total' => 400, 'decode_tokens_total' => 120,
                    'prompt' => 'PRIVATE PROMPT MUST NOT BE PERSISTED', 'id_task' => 9123,
                ],
            ]],
        ], $now);

        $sample = DB::table('model_runtime_samples')->first();
        self::assertSame(9000, (int) $sample->active_prompt_tokens);
        self::assertSame(8600, (int) $sample->active_prompt_tokens_processed);
        self::assertSame(400, (int) $sample->active_prompt_tokens_cached);
        self::assertSame(120, (int) $sample->active_decode_tokens);
        self::assertSame(4096, (int) $sample->active_output_budget_tokens);
        self::assertStringNotContainsString('PRIVATE PROMPT', json_encode($sample, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('9123', json_encode($sample, JSON_THROW_ON_ERROR));
        $inventory = DB::table('model_inventory')->first();
        self::assertSame(1048576, (int) $inventory->native_context);
        self::assertSame(56376690560, (int) $inventory->parameter_count);
        self::assertSame('Q6_K', $inventory->quantization);
        self::assertStringNotContainsString('private_raw', (string) $inventory->catalog_metadata);
    }

    public function test_model_lifecycle_events_are_deduplicated_and_keep_observation_time(): void
    {
        $serverId = '123e4567-e89b-12d3-a456-426614174042';
        $base = CarbonImmutable::parse('2026-12-14 08:00:00.000000', 'UTC');
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $base,
            'last_seen_at' => $base, 'created_at' => $base, 'updated_at' => $base,
        ]);

        $command = new CollectTelemetryCommand;
        $persist = new \ReflectionMethod($command, 'persistModels');
        $persist->setAccessible(true);
        $snapshot = static function (CarbonImmutable $at, string $status) use ($serverId): array {
            return [[
                'server_id' => $serverId,
                'sampled_at' => $at->format('Y-m-d H:i:s.u'),
                'data' => [[
                    'model_id' => 'qwen-test', 'display_name' => 'Qwen Test', 'status' => $status,
                    'configuration' => [], 'sample' => [],
                ]],
            ], $at->format('Y-m-d H:i:s.u')];
        };

        foreach ([
            [$base, 'loading'],
            [$base->addSeconds(5), 'loading'],
            [$base->addSeconds(10), 'loaded'],
        ] as [$at, $status]) {
            [$record, $now] = $snapshot($at, $status);
            $persist->invoke($command, $record, $now);
        }

        $events = DB::table('model_lifecycle_events')->orderBy('observed_at')->get();
        self::assertCount(2, $events);
        self::assertSame('discovered', $events[0]->event_type);
        self::assertNull($events[0]->from_status);
        self::assertSame('loading', $events[0]->to_status);
        self::assertSame($base->format('Y-m-d H:i:s.u'), $events[0]->observed_at);
        self::assertSame('status_changed', $events[1]->event_type);
        self::assertSame('loading', $events[1]->from_status);
        self::assertSame('loaded', $events[1]->to_status);
        self::assertSame($base->addSeconds(10)->format('Y-m-d H:i:s.u'), $events[1]->observed_at);
        self::assertSame('llama-router', $events[1]->source);
        self::assertNotSame($events[0]->observed_at, $events[1]->observed_at);

        $from = urlencode($base->toIso8601String());
        $to = urlencode($base->addSeconds(15)->toIso8601String());
        $user = User::create([
            'name' => 'Model telemetry tester', 'email' => 'model-events@example.test', 'password' => 'password',
        ]);
        $this->actingAs($user, 'sanctum')
            ->getJson("/api/models/qwen-test/events?from={$from}&to={$to}")
            ->assertOk()
            ->assertJsonPath('meta.count', 2)
            ->assertJsonPath('data.0.event_type', 'status_changed')
            ->assertJsonPath('data.0.observed_at', $base->addSeconds(10)->format('Y-m-d H:i:s.u'))
            ->assertJsonPath('data.0.source', 'llama-router')
            ->assertJsonMissingPath('data.0.exact_transition_at');
    }
}
