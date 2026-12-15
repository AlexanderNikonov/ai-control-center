<?php

namespace Tests\Feature;

use App\Console\Commands\CollectTelemetryCommand;
use App\Http\Controllers\LlmRequestController;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LlmRequestControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public function test_collector_replays_start_and_finish_metadata_without_payloads(): void
    {
        $now = CarbonImmutable::now('UTC');
        $serverId = '123e4567-e89b-12d3-a456-426614174005';
        $started = $now->subSeconds(3);
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $started,
            'last_seen_at' => $now, 'created_at' => $started, 'updated_at' => $now,
        ]);
        $requestId = '5f085359-3976-47c2-9576-a340e94942f6';
        $record = [
            'server_id' => $serverId,
            'sampled_at' => $now->format('Y-m-d H:i:s.u'),
            'data' => [
                'next_cursor' => 's=entry;i=3;b=boot;m=4;t=5;x=6',
                'entries' => [
                    [
                        'request_id' => $requestId, 'event' => 'started', 'model_id' => 'qwen4-original',
                        'endpoint' => 'chat_completions', 'client_source' => 'unknown',
                        'llama_slot_id' => 0, 'slot_assignment_basis' => 'model_profile_parallel_1',
                        'started_at' => $started->toIso8601String(), 'observed_at' => $started->toIso8601String(),
                    ],
                    [
                        'request_id' => $requestId, 'event' => 'finished', 'model_id' => 'qwen4-original',
                        'endpoint' => 'chat_completions', 'client_source' => 'unknown',
                        'llama_slot_id' => 0, 'slot_assignment_basis' => 'model_profile_parallel_1',
                        'started_at' => $started->toIso8601String(), 'observed_at' => $now->toIso8601String(),
                        'http_status' => 200, 'backend_first_output_ms' => 431, 'gateway_first_output_ms' => 982,
                        'queue_wait_ms' => 287, 'duration_ms' => 1200,
                        'prompt_tokens' => 101, 'completion_tokens' => 20, 'reasoning_tokens' => 5,
                        'cached_prompt_tokens' => 80, 'decode_window_ms' => 700, 'token_usage_source' => 'upstream_sse',
                        'result' => 'completed', 'error_code' => null, 'prompt' => 'must not be persisted',
                    ],
                    [
                        'request_id' => '5f085359-3976-47c2-9576-a340e94942f7', 'event' => 'finished', 'model_id' => 'qwen4-original',
                        'endpoint' => 'responses', 'client_source' => 'unknown',
                        'started_at' => $started->toIso8601String(), 'observed_at' => $now->toIso8601String(),
                        'http_status' => 500, 'duration_ms' => 700, 'result' => 'error', 'error_code' => 'cuda_oom',
                        'upstream_payload' => 'CUDA error details and private body must not persist',
                    ],
                ],
            ],
        ];
        $command = new CollectTelemetryCommand;
        $persist = new \ReflectionMethod($command, 'persistLlmRequestEvents');
        $persist->setAccessible(true);
        $persist->invoke($command, $record, $now->format('Y-m-d H:i:s.u'));
        $persist->invoke($command, $record, $now->format('Y-m-d H:i:s.u'));

        self::assertSame(2, DB::table('llm_requests')->count());
        self::assertSame('completed', DB::table('llm_requests')->value('status'));
        self::assertSame(431, (int) DB::table('llm_requests')->value('backend_first_output_ms'));
        self::assertSame(982, (int) DB::table('llm_requests')->value('gateway_first_output_ms'));
        self::assertSame(287, (int) DB::table('llm_requests')->value('queue_wait_ms'));
        self::assertSame(0, (int) DB::table('llm_requests')->value('llama_slot_id'));
        self::assertSame('model_profile_parallel_1', DB::table('llm_requests')->value('slot_assignment_basis'));
        self::assertSame(101, (int) DB::table('llm_requests')->value('prompt_tokens'));
        self::assertSame(20, (int) DB::table('llm_requests')->value('completion_tokens'));
        self::assertSame(80, (int) DB::table('llm_requests')->value('cached_prompt_tokens'));
        self::assertSame('upstream_sse', DB::table('llm_requests')->value('token_usage_source'));
        self::assertSame('model-request-journal', DB::table('telemetry_journal_cursors')->value('source'));
        self::assertSame('cuda_oom', DB::table('llm_requests')->where('request_id', '5f085359-3976-47c2-9576-a340e94942f7')->value('error_code'));
        self::assertFalse(Schema::hasColumn('llm_requests', 'prompt'));
        self::assertFalse(Schema::hasColumn('llm_requests', 'response'));
    }

    public function test_request_event_spool_preserves_only_valid_slot_assignment_metadata(): void
    {
        $command = new CollectTelemetryCommand;
        $method = new \ReflectionMethod($command, 'safeLlmRequestEventPayload');
        $method->setAccessible(true);
        $now = CarbonImmutable::now('UTC')->toIso8601String();
        $safe = $method->invoke($command, [
            'next_cursor' => 's=entry;i=5;b=boot;m=4;t=5;x=6',
            'entries' => [[
                'request_id' => '5f085359-3976-47c2-9576-a340e94942f6',
                'event' => 'started', 'endpoint' => 'responses', 'client_source' => 'unknown',
                'model_id' => 'qwen4-original', 'started_at' => $now, 'observed_at' => $now,
                'llama_slot_id' => 0, 'slot_assignment_basis' => 'model_profile_parallel_1',
                'prompt' => 'secret prompt is never spooled',
            ], [
                'request_id' => '5f085359-3976-47c2-9576-a340e94942f7',
                'event' => 'started', 'endpoint' => 'responses', 'client_source' => 'unknown',
                'model_id' => 'qwen4-original', 'started_at' => $now, 'observed_at' => $now,
                'llama_slot_id' => 1, 'slot_assignment_basis' => 'model_profile_parallel_1',
            ]],
        ]);

        self::assertCount(1, $safe['entries']);
        self::assertSame(0, $safe['entries'][0]['llama_slot_id']);
        self::assertSame('model_profile_parallel_1', $safe['entries'][0]['slot_assignment_basis']);
        self::assertArrayNotHasKey('prompt', $safe['entries'][0]);
        self::assertStringNotContainsString('secret prompt', json_encode($safe));
    }

    public function test_authorized_request_history_api_is_paginated_and_never_returns_payload_fields(): void
    {
        $now = CarbonImmutable::now('UTC');
        $serverId = '123e4567-e89b-12d3-a456-426614174006';
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $now,
            'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('llm_requests')->insert([
            'server_id' => $serverId, 'request_id' => '5f085359-3976-47c2-9576-a340e94942f7',
            'model_id' => 'qwen4-original', 'endpoint' => 'responses', 'client_source' => 'unknown',
            'llama_slot_id' => 0, 'slot_assignment_basis' => 'model_profile_parallel_1',
            'status' => 'completed', 'started_at' => $now, 'finished_at' => $now,
            'http_status' => 200, 'backend_first_output_ms' => 400, 'gateway_first_output_ms' => 720,
            'queue_wait_ms' => 250, 'duration_ms' => 900,
            'prompt_tokens' => 300, 'completion_tokens' => 55, 'reasoning_tokens' => 12,
            'cached_prompt_tokens' => 100, 'decode_window_ms' => 500, 'token_usage_source' => 'upstream_sse',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $controller = new LlmRequestController;
        $data = $controller->index(Request::create('/api/llm/requests', 'GET', ['per_page' => 10]))->getData(true);
        self::assertSame(1, $data['meta']['total']);
        self::assertSame(1, $data['meta']['summary']['request_count']);
        self::assertSame(0, $data['meta']['summary']['in_progress_count']);
        self::assertSame(0, $data['meta']['summary']['error_count']);
        self::assertSame(400, $data['meta']['summary']['avg_first_output_ms']);
        self::assertSame(720, $data['meta']['summary']['avg_gateway_first_output_ms']);
        self::assertSame(1, $data['meta']['summary']['gateway_first_output_count']);
        self::assertSame(250, $data['meta']['summary']['avg_queue_wait_ms']);
        self::assertSame(1, $data['meta']['summary']['queue_timed_request_count']);
        self::assertSame(900, $data['meta']['summary']['avg_duration_ms']);
        self::assertSame(1, $data['meta']['summary']['token_usage']['measured_request_count']);
        self::assertSame(300, $data['meta']['summary']['token_usage']['prompt_tokens_total']);
        self::assertSame(55, $data['meta']['summary']['token_usage']['completion_tokens_total']);
        self::assertSame(12, $data['meta']['summary']['token_usage']['reasoning_tokens_total']);
        self::assertSame(100, $data['meta']['summary']['token_usage']['cached_prompt_tokens_total']);
        self::assertSame(1, $data['meta']['summary']['status_counts']['completed']);
        self::assertSame('unknown', $data['data'][0]['client_source']);
        self::assertSame(0, $data['data'][0]['llama_slot_id']);
        self::assertSame('model_profile_parallel_1', $data['data'][0]['slot_assignment_basis']);
        self::assertSame(400, $data['data'][0]['backend_first_output_ms']);
        self::assertSame(720, $data['data'][0]['gateway_first_output_ms']);
        self::assertSame(250, $data['data'][0]['queue_wait_ms']);
        self::assertSame(300, $data['data'][0]['prompt_tokens']);
        self::assertSame(55, $data['data'][0]['completion_tokens']);
        self::assertSame('upstream_sse', $data['data'][0]['token_usage_source']);
        self::assertFalse($data['meta']['payloads_stored']);
        self::assertArrayNotHasKey('prompt', $data['data'][0]);
        self::assertArrayNotHasKey('response', $data['data'][0]);
        $filtered = $controller->index(Request::create('/api/llm/requests', 'GET', [
            'request_id' => '5f085359-3976-47c2-9576-a340e94942f7',
        ]))->getData(true);
        self::assertSame(1, $filtered['meta']['total']);
        self::assertSame('5f085359-3976-47c2-9576-a340e94942f7', $filtered['data'][0]['request_id']);
        self::assertSame(401, $this->getJson('/api/llm/requests')->getStatusCode());

        $empty = $controller->index(Request::create('/api/llm/requests', 'GET', [
            'from' => '2000-01-01T00:00:00Z', 'to' => '2000-01-02T00:00:00Z',
        ]));
        $emptyJson = json_decode($empty->getContent());
        self::assertSame(0, $emptyJson->meta->summary->request_count);
        self::assertIsObject($emptyJson->meta->summary->status_counts);
        self::assertSame([], $emptyJson->meta->latency_history);
    }

    public function test_latency_history_aggregates_only_available_timings_in_bounded_buckets(): void
    {
        $from = CarbonImmutable::parse('2026-12-13T10:20:00Z');
        $serverId = '123e4567-e89b-12d3-a456-426614174007';
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $from,
            'last_seen_at' => $from->addMinutes(3), 'created_at' => $from, 'updated_at' => $from,
        ]);
        foreach ([
            ['5f085359-3976-47c2-9576-a340e94942f8', 120, 200, 50, 800, 'completed'],
            ['5f085359-3976-47c2-9576-a340e94942f9', 240, 420, 100, 1000, 'completed'],
            ['5f085359-3976-47c2-9576-a340e94942fa', null, null, null, null, 'error'],
        ] as $index => [$requestId, $firstOutput, $gatewayFirstOutput, $queueWait, $duration, $status]) {
            $started = $from->addSeconds(5 + ($index * 10));
            DB::table('llm_requests')->insert([
                'server_id' => $serverId, 'request_id' => $requestId,
                'model_id' => 'qwen4-original', 'endpoint' => 'responses', 'client_source' => 'unknown',
                'status' => $status, 'started_at' => $started, 'finished_at' => $started->addSeconds(1),
                'http_status' => $status === 'error' ? 500 : 200,
                'backend_first_output_ms' => $firstOutput, 'gateway_first_output_ms' => $gatewayFirstOutput,
                'queue_wait_ms' => $queueWait, 'duration_ms' => $duration,
                'created_at' => $started, 'updated_at' => $started,
            ]);
        }

        $data = (new LlmRequestController)->index(Request::create('/api/llm/requests', 'GET', [
            'from' => $from->toIso8601String(), 'to' => $from->addMinutes(3)->toIso8601String(),
        ]))->getData(true);

        self::assertSame(60, $data['meta']['latency_resolution_seconds']);
        self::assertCount(1, $data['meta']['latency_history']);
        $bucket = $data['meta']['latency_history'][0];
        self::assertSame(3, $bucket['sample_count']);
        self::assertSame(1, $bucket['error_count']);
        self::assertSame(2, $bucket['first_output_count']);
        self::assertSame(180, $bucket['first_output_avg_ms']);
        self::assertSame(120, $bucket['first_output_min_ms']);
        self::assertSame(240, $bucket['first_output_max_ms']);
        self::assertSame(2, $bucket['gateway_first_output_count']);
        self::assertSame(310, $bucket['gateway_first_output_avg_ms']);
        self::assertSame(200, $bucket['gateway_first_output_min_ms']);
        self::assertSame(420, $bucket['gateway_first_output_max_ms']);
        self::assertSame(2, $bucket['queue_wait_count']);
        self::assertSame(75, $bucket['queue_wait_avg_ms']);
        self::assertSame(50, $bucket['queue_wait_min_ms']);
        self::assertSame(100, $bucket['queue_wait_max_ms']);
        self::assertSame(2, $bucket['duration_count']);
        self::assertSame(900, $bucket['duration_avg_ms']);
        self::assertSame(800, $bucket['duration_min_ms']);
        self::assertSame(1000, $bucket['duration_max_ms']);
    }

    public function test_token_usage_history_groups_measured_values_and_preserves_unmeasured_gaps(): void
    {
        $from = CarbonImmutable::parse('2026-12-13T10:20:00Z');
        $serverId = '123e4567-e89b-12d3-a456-426614174010';
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $from,
            'last_seen_at' => $from->addMinutes(3), 'created_at' => $from, 'updated_at' => $from,
        ]);
        foreach ([
            ['5f085359-3976-47c2-9576-a340e94942fd', 100, 25, 30, $from->addSeconds(5)],
            ['5f085359-3976-47c2-9576-a340e94942fe', null, null, null, $from->addSeconds(15)],
            ['5f085359-3976-47c2-9576-a340e94942ff', 80, 15, null, $from->addSeconds(25)],
            ['5f085359-3976-47c2-9576-a340e94942f0', null, null, null, $from->addMinute()->addSeconds(5)],
        ] as [$requestId, $promptTokens, $completionTokens, $cachedTokens, $started]) {
            DB::table('llm_requests')->insert([
                'server_id' => $serverId, 'request_id' => $requestId,
                'model_id' => 'qwen4-original', 'endpoint' => 'responses', 'client_source' => 'unknown',
                'status' => 'completed', 'started_at' => $started, 'finished_at' => $started->addSeconds(1),
                'prompt_tokens' => $promptTokens, 'completion_tokens' => $completionTokens,
                'cached_prompt_tokens' => $cachedTokens,
                'token_usage_source' => $promptTokens === null ? null : 'upstream_sse',
                'created_at' => $started, 'updated_at' => $started,
            ]);
        }

        $data = (new LlmRequestController)->index(Request::create('/api/llm/requests', 'GET', [
            'from' => $from->toIso8601String(), 'to' => $from->addMinutes(3)->toIso8601String(),
        ]))->getData(true);

        self::assertSame(60, $data['meta']['latency_resolution_seconds']);
        self::assertCount(2, $data['meta']['token_usage_history']);
        self::assertSame(3, $data['meta']['token_usage_history'][0]['sample_count']);
        self::assertSame(2, $data['meta']['token_usage_history'][0]['prompt_token_request_count']);
        self::assertSame(180, $data['meta']['token_usage_history'][0]['prompt_tokens']);
        self::assertSame(2, $data['meta']['token_usage_history'][0]['completion_token_request_count']);
        self::assertSame(40, $data['meta']['token_usage_history'][0]['completion_tokens']);
        self::assertSame(1, $data['meta']['token_usage_history'][0]['cached_prompt_token_request_count']);
        self::assertSame(30, $data['meta']['token_usage_history'][0]['cached_prompt_tokens']);
        self::assertSame(1, $data['meta']['token_usage_history'][1]['sample_count']);
        self::assertSame(0, $data['meta']['token_usage_history'][1]['prompt_token_request_count']);
        self::assertNull($data['meta']['token_usage_history'][1]['prompt_tokens']);
        self::assertNull($data['meta']['token_usage_history'][1]['completion_tokens']);
        self::assertNull($data['meta']['token_usage_history'][1]['cached_prompt_tokens']);
    }

    public function test_self_reported_client_categories_are_persisted_filtered_and_aggregated_without_identity(): void
    {
        $now = CarbonImmutable::now('UTC');
        $serverId = '123e4567-e89b-12d3-a456-426614174009';
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $now,
            'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $requestId = '5f085359-3976-47c2-9576-a340e94942fc';
        $record = [
            'server_id' => $serverId,
            'data' => [
                'next_cursor' => 's=entry;i=12;b=boot;m=4;t=5;x=6',
                'entries' => [[
                    'request_id' => $requestId, 'event' => 'started', 'model_id' => 'qwen4-original',
                    'endpoint' => 'responses', 'client_source' => 'codex', 'client_source_basis' => 'reported_user_agent',
                    'llama_slot_id' => 0, 'slot_assignment_basis' => 'model_profile_parallel_1',
                    'started_at' => $now->subSeconds(2)->toIso8601String(), 'observed_at' => $now->subSeconds(2)->toIso8601String(),
                ], [
                    'request_id' => $requestId, 'event' => 'finished', 'model_id' => 'qwen4-original',
                    'endpoint' => 'responses', 'client_source' => 'codex', 'client_source_basis' => 'reported_user_agent',
                    'llama_slot_id' => 0, 'slot_assignment_basis' => 'model_profile_parallel_1',
                    'started_at' => $now->subSeconds(2)->toIso8601String(), 'observed_at' => $now->toIso8601String(),
                    'http_status' => 200, 'duration_ms' => 900, 'result' => 'completed', 'error_code' => null,
                    'prompt_tokens' => 50, 'completion_tokens' => 7, 'token_usage_source' => 'upstream_sse',
                ]],
            ],
        ];
        $command = new CollectTelemetryCommand;
        $persist = new \ReflectionMethod($command, 'persistLlmRequestEvents');
        $persist->setAccessible(true);
        $persist->invoke($command, $record, $now->format('Y-m-d H:i:s.u'));

        self::assertSame('codex', DB::table('llm_requests')->value('client_source'));
        self::assertSame('reported_user_agent', DB::table('llm_requests')->value('client_source_basis'));
        self::assertFalse(Schema::hasColumn('llm_requests', 'user_agent'));
        $controller = new LlmRequestController;
        $filtered = $controller->index(Request::create('/api/llm/requests', 'GET', ['client_source' => 'codex']))->getData(true);
        self::assertSame(1, $filtered['meta']['total']);
        self::assertSame('codex', $filtered['data'][0]['client_source']);
        self::assertSame('reported_user_agent', $filtered['data'][0]['client_source_basis']);
        self::assertSame(1, $filtered['meta']['client_sources'][0]['request_count']);
        self::assertSame(1, $filtered['meta']['client_sources'][0]['token_usage_request_count']);
        self::assertSame(50, $filtered['meta']['client_sources'][0]['prompt_tokens_total']);
        self::assertSame(7, $filtered['meta']['client_sources'][0]['completion_tokens_total']);
        self::assertStringContainsString('may be spoofed', $filtered['meta']['client_attribution']);
        self::assertSame(0, $filtered['data'][0]['llama_slot_id']);
        self::assertSame('model_profile_parallel_1', $filtered['data'][0]['slot_assignment_basis']);
        $this->actingAs($this->makeUser(), 'sanctum');
        $this->getJson('/api/llm/requests?client_source=arbitrary')->assertUnprocessable();
    }

    public function test_full_history_export_is_authenticated_filtered_streaming_and_formula_safe(): void
    {
        $now = CarbonImmutable::now('UTC');
        $serverId = '123e4567-e89b-12d3-a456-426614174008';
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $now,
            'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('llm_requests')->insert([
            'server_id' => $serverId, 'request_id' => '5f085359-3976-47c2-9576-a340e94942fb',
            'model_id' => '=HYPERLINK("https://example.invalid")', 'endpoint' => 'responses', 'client_source' => 'unknown',
            'status' => 'completed', 'started_at' => $now, 'finished_at' => $now,
            'http_status' => 200, 'backend_first_output_ms' => 500, 'queue_wait_ms' => 300, 'duration_ms' => 900,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        $this->get('/api/llm/requests/export?format=json')->assertUnauthorized();
        $this->actingAs($this->makeUser(), 'sanctum');

        $json = $this->get('/api/llm/requests/export?'.http_build_query([
            'format' => 'json', 'from' => $now->subMinute()->toIso8601String(),
            'to' => $now->addMinute()->toIso8601String(), 'endpoint' => 'responses',
        ]))->assertOk()->assertHeader('content-type', 'application/json; charset=UTF-8')
            ->assertHeader('cache-control', 'no-store, private');
        $records = json_decode($json->streamedContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(1, $records);
        self::assertSame('=HYPERLINK("https://example.invalid")', $records[0]['model_id']);
        self::assertSame(300, $records[0]['queue_wait_ms']);
        self::assertArrayHasKey('llama_slot_id', $records[0]);
        self::assertNull($records[0]['llama_slot_id']);
        self::assertArrayHasKey('prompt_tokens', $records[0]);
        self::assertNull($records[0]['prompt_tokens']);
        self::assertArrayNotHasKey('prompt', $records[0]);
        self::assertArrayNotHasKey('response', $records[0]);

        $csv = $this->get('/api/llm/requests/export?'.http_build_query([
            'format' => 'csv', 'from' => $now->subMinute()->toIso8601String(),
            'to' => $now->addMinute()->toIso8601String(), 'status' => 'completed',
        ]))->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $csvContent = $csv->streamedContent();
        self::assertStringContainsString("\xEF\xBB\xBF", $csvContent);
        self::assertStringContainsString("'=HYPERLINK", $csvContent);
        self::assertStringContainsString('request_id', $csvContent);
        self::assertStringContainsString('queue_wait_ms', $csvContent);
        self::assertStringContainsString('slot_assignment_basis', $csvContent);
        self::assertStringContainsString(';300;', $csvContent);
    }

    private function makeUser(): User
    {
        return User::create([
            'name' => 'Export Tester', 'email' => 'export@example.test',
            'password' => Hash::make('test-only-password'), 'role' => 'admin',
        ]);
    }
}
