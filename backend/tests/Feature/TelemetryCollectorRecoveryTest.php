<?php

namespace Tests\Feature;

use App\Console\Commands\CollectTelemetryCommand;
use App\Services\HostAgentReader;
use App\Services\LlamaRouterReader;
use App\Services\TelemetrySpool;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class TelemetryCollectorRecoveryTest extends TestCase
{
    private string $storageDirectory;

    private array $containerFixtures = [];

    private array $requestEventsFixture = ['entries' => [], 'next_cursor' => 's=1;i=2;b=boot;m=3;t=4;x=5'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);

        $this->storageDirectory = sys_get_temp_dir().'/telemetry-collector-recovery-'.Str::uuid();
        File::ensureDirectoryExists($this->storageDirectory);
        $this->app->useStoragePath($this->storageDirectory);
        $client = Mockery::mock(HostAgentReader::class);
        $client->shouldReceive('get')->andReturnUsing(fn (string $path): array => $this->hostAgentResponse($path));
        $this->app->instance(HostAgentReader::class, $client);

        $router = Mockery::mock(LlamaRouterReader::class);
        $router->shouldReceive('snapshot')->andReturn([]);
        $this->app->instance(LlamaRouterReader::class, $router);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storageDirectory);
        parent::tearDown();
    }

    public function test_second_collector_exits_without_reading_or_persisting_when_singleton_lock_is_held(): void
    {
        $telemetryDirectory = $this->storageDirectory.'/app/telemetry';
        File::ensureDirectoryExists($telemetryDirectory);
        $lock = fopen($telemetryDirectory.'/collector.lock', 'c');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        $hostAgent = Mockery::mock(HostAgentReader::class);
        $hostAgent->shouldNotReceive('get');
        $this->app->instance(HostAgentReader::class, $hostAgent);
        $router = Mockery::mock(LlamaRouterReader::class);
        $router->shouldNotReceive('snapshot');
        $this->app->instance(LlamaRouterReader::class, $router);

        try {
            self::assertSame(1, Artisan::call('telemetry:collect', ['--once' => true]));
            self::assertStringContainsString('Another telemetry collector holds the singleton lock.', Artisan::output());
            self::assertSame(0, DB::table('telemetry_servers')->count());
            self::assertSame(0, DB::table('system_samples')->count());
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function test_collector_uses_bounded_database_interval_override(): void
    {
        $now = now('UTC');
        DB::table('settings')->insert([
            'key' => 'telemetry.collection_interval_seconds', 'value' => '15', 'created_at' => $now, 'updated_at' => $now,
        ]);

        self::assertSame(0, Artisan::call('telemetry:collect', ['--once' => true]));
        self::assertStringContainsString('interval=15s', Artisan::output());
    }

    public function test_model_runtime_poll_interval_defaults_to_five_seconds_and_is_bounded(): void
    {
        $command = new CollectTelemetryCommand;
        $interval = new \ReflectionMethod($command, 'modelSampleIntervalSeconds');
        $interval->setAccessible(true);

        config(['telemetry.model_sample_interval_seconds' => null]);
        self::assertSame(5, $interval->invoke($command));
        config(['telemetry.model_sample_interval_seconds' => 3]);
        self::assertSame(5, $interval->invoke($command));
        config(['telemetry.model_sample_interval_seconds' => 20]);
        self::assertSame(20, $interval->invoke($command));
        config(['telemetry.model_sample_interval_seconds' => 999]);
        self::assertSame(300, $interval->invoke($command));
    }

    public function test_directory_size_interval_defaults_to_twelve_hours_and_is_bounded(): void
    {
        $command = new CollectTelemetryCommand;
        $interval = new \ReflectionMethod($command, 'directorySizeIntervalSeconds');
        $interval->setAccessible(true);

        config(['telemetry.directory_size_interval_seconds' => null]);
        self::assertSame(43200, $interval->invoke($command));
        config(['telemetry.directory_size_interval_seconds' => 60]);
        self::assertSame(3600, $interval->invoke($command));
        config(['telemetry.directory_size_interval_seconds' => 21600]);
        self::assertSame(21600, $interval->invoke($command));
        config(['telemetry.directory_size_interval_seconds' => 999999]);
        self::assertSame(86400, $interval->invoke($command));
    }

    public function test_directory_size_payload_is_allowlisted_and_persists_unavailable_as_null(): void
    {
        $serverId = (string) Str::uuid();
        $at = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'isolated-test-host', 'first_seen_at' => $at,
            'last_seen_at' => $at, 'created_at' => $at, 'updated_at' => $at,
        ]);
        $command = new CollectTelemetryCommand;
        $sanitize = new \ReflectionMethod($command, 'safeDirectorySizePayload');
        $sanitize->setAccessible(true);
        $safe = $sanitize->invoke($command, ['entries' => [
            ['scope' => 'model_store', 'size_bytes' => 123456, 'available' => true, 'path' => '/private/path'],
            ['scope' => 'system_journal', 'size_bytes' => null, 'available' => false, 'reason_code' => 'scan_timeout'],
            ['scope' => 'backup_store', 'size_bytes' => 999, 'available' => true],
            ['scope' => 'model_store', 'size_bytes' => 999, 'available' => true],
        ]]);
        self::assertSame([
            ['scope' => 'model_store', 'size_bytes' => 123456, 'available' => true, 'reason_code' => null],
            ['scope' => 'system_journal', 'size_bytes' => null, 'available' => false, 'reason_code' => 'scan_timeout'],
        ], $safe['entries']);
        self::assertStringNotContainsString('/private/path', json_encode($safe, JSON_THROW_ON_ERROR));

        $persist = new \ReflectionMethod($command, 'persistBatch');
        $persist->setAccessible(true);
        $persist->invoke($command, [[
            'type' => 'directory_sizes', 'server_id' => $serverId, 'sampled_at' => $at, 'data' => $safe,
        ]], $serverId);
        $rows = DB::table('directory_size_samples')->orderBy('scope')->get()->keyBy('scope');
        self::assertCount(2, $rows);
        self::assertSame(123456, (int) $rows['model_store']->size_bytes);
        self::assertSame('available', $rows['model_store']->availability);
        self::assertNull($rows['system_journal']->size_bytes);
        self::assertSame('unavailable', $rows['system_journal']->availability);
        self::assertSame('scan_timeout', $rows['system_journal']->reason_code);
    }

    public function test_failed_database_batch_is_queued_then_replayed_once_after_recovery(): void
    {
        $databaseUnavailable = true;
        DB::connection()->beforeExecuting(function () use (&$databaseUnavailable): void {
            if ($databaseUnavailable) {
                throw new \RuntimeException('isolated test database outage');
            }
        });

        self::assertSame(1, Artisan::call('telemetry:collect', ['--once' => true]));
        $databaseUnavailable = false;
        self::assertSame(0, DB::table('telemetry_servers')->count());

        $spool = new TelemetrySpool($this->storageDirectory.'/app/telemetry', 1_048_576);
        $failedStatus = $spool->status();
        self::assertSame('degraded', $failedStatus['status']);
        self::assertGreaterThan(0, $failedStatus['queued_snapshots']);
        self::assertGreaterThan(0, $failedStatus['db_consecutive_errors']);

        $failedBatch = $spool->readBatch(100);
        foreach ($failedBatch['records'] as $record) {
            $spool->append($record);
        }
        self::assertSame($failedStatus['queued_snapshots'] * 2, $spool->stats()['queued_snapshots']);

        // Simulate the documented bounded retry interval expiring without sleeping in the test.
        $spool->updateStatus(['db_retry_after_epoch' => 0]);
        $retryExitCode = Artisan::call('telemetry:collect', ['--once' => true]);
        self::assertSame(0, $retryExitCode, Artisan::output().' '.json_encode($spool->status(), JSON_THROW_ON_ERROR));

        self::assertSame(1, DB::table('telemetry_servers')->count());
        self::assertSame(2, DB::table('system_samples')->count());
        self::assertSame(2, DB::table('gpu_samples')->count());
        self::assertSame(4, DB::table('gpu_process_samples')->count());
        self::assertEqualsCanonicalizing([42.5, 42.5, null, null], DB::table('gpu_process_samples')->pluck('gpu_utilization_percent')->map(fn ($value): ?float => $value === null ? null : (float) $value)->all());
        $system = DB::table('system_samples')->orderBy('sampled_at')->first();
        self::assertSame(12.5, (float) $system->cpu_user_percent);
        self::assertSame(2, (int) $system->thread_count);
        self::assertSame(8192, (int) $system->swap_in_bytes_total);
        self::assertSame(1, (int) $system->oom_kill_total);
        $core = DB::table('cpu_core_samples')->first();
        self::assertSame(3200.0, (float) $core->frequency_mhz);
        self::assertSame(44.0, (float) $core->temperature_c);
        self::assertSame(0, $spool->stats()['queued_snapshots']);
        self::assertSame(0, $spool->status()['db_consecutive_errors']);
        self::assertSame('healthy', DB::table('telemetry_collector_health')->value('status'));
    }

    public function test_spool_never_persists_unrecognized_request_payload_fields(): void
    {
        $this->requestEventsFixture = [
            'next_cursor' => 's=privacy;i=2;b=boot;m=3;t=4;x=5',
            'entries' => [[
                'request_id' => '5f085359-3976-47c2-9576-a340e94942f6',
                'event' => 'finished', 'started_at' => '2026-12-13T10:00:00+00:00',
                'observed_at' => '2026-12-13T10:00:02+00:00', 'model_id' => 'qwen4-original',
                'endpoint' => 'responses', 'client_source' => 'codex', 'client_source_basis' => 'reported_user_agent',
                'result' => 'completed', 'http_status' => 200, 'duration_ms' => 2000,
                'prompt_tokens' => 321, 'completion_tokens' => 55, 'token_usage_source' => 'upstream_sse',
                'prompt' => 'never write this secret prompt',
                'response' => 'never write this secret response',
                'reasoning' => 'never write this secret reasoning',
                'tool_results' => 'never write this secret tool result',
                'files' => 'never write this private file content',
                'authorization' => 'Bearer never-write-this-token',
            ]],
            'arbitrary_private_data' => 'never write this unknown field',
        ];
        DB::connection()->beforeExecuting(function (string $query): void {
            if (preg_match('/\A\s*(insert|update)\b/i', $query) === 1) {
                throw new \RuntimeException('isolated write failure');
            }
        });

        self::assertSame(1, Artisan::call('telemetry:collect', ['--once' => true]));

        $spool = new TelemetrySpool($this->storageDirectory.'/app/telemetry', 1_048_576);
        $queued = $spool->readBatch(100)['records'];
        $requestRecord = collect($queued)->firstWhere('type', 'llm_request_events');
        self::assertIsArray($requestRecord);
        $serialized = json_encode($requestRecord, JSON_THROW_ON_ERROR);
        foreach ([
            'never write this secret prompt', 'never write this secret response',
            'never write this secret reasoning', 'never write this secret tool result',
            'never write this private file content', 'Bearer never-write-this-token',
            'never write this unknown field',
        ] as $secret) {
            self::assertStringNotContainsString($secret, $serialized);
        }
        self::assertSame(321, $requestRecord['data']['entries'][0]['prompt_tokens']);
        self::assertSame(55, $requestRecord['data']['entries'][0]['completion_tokens']);
        self::assertArrayNotHasKey('prompt', $requestRecord['data']['entries'][0]);
        self::assertArrayNotHasKey('response', $requestRecord['data']['entries'][0]);
    }

    public function test_container_scope_transitions_use_only_complete_adjacent_samples(): void
    {
        $now = CarbonImmutable::parse('2026-12-13T12:00:00Z');
        CarbonImmutable::setTestNow($now);
        $scopeA = str_repeat('a', 64);
        $scopeB = str_repeat('b', 64);
        try {
            $this->containerFixtures = [[
                'container_id' => $scopeA, 'scope_populated' => true,
                'memory_current_bytes' => 1000, 'memory_limit_bytes' => null,
            ]];
            self::assertSame(0, Artisan::call('telemetry:collect', ['--once' => true]), Artisan::output());

            CarbonImmutable::setTestNow($now->addSeconds(15));
            $this->containerFixtures = [
                ['container_id' => $scopeA, 'scope_populated' => false, 'memory_current_bytes' => 900, 'memory_limit_bytes' => null],
                ['container_id' => $scopeB, 'scope_populated' => true, 'memory_current_bytes' => 2000, 'memory_limit_bytes' => null],
            ];
            self::assertSame(0, Artisan::call('telemetry:collect', ['--once' => true]), Artisan::output());

            CarbonImmutable::setTestNow($now->addSeconds(30));
            $this->containerFixtures = [
                ['container_id' => $scopeB, 'scope_populated' => true, 'memory_current_bytes' => 2050],
                ['container_id' => 'invalid-scope-id', 'scope_populated' => true],
            ];
            self::assertSame(0, Artisan::call('telemetry:collect', ['--once' => true]), Artisan::output());

            CarbonImmutable::setTestNow($now->addSeconds(45));
            $this->containerFixtures = [[
                'container_id' => $scopeB, 'scope_populated' => true,
                'memory_current_bytes' => 2100, 'memory_limit_bytes' => null,
            ]];
            self::assertSame(0, Artisan::call('telemetry:collect', ['--once' => true]), Artisan::output());

            CarbonImmutable::setTestNow($now->addSeconds(120));
            self::assertSame(0, Artisan::call('telemetry:collect', ['--once' => true]), Artisan::output());

            self::assertSame(4, DB::table('container_scope_snapshots')->count());
            self::assertSame(6, DB::table('container_samples')->count());
            $events = DB::table('container_scope_events')->orderBy('observed_at')->get();
            self::assertCount(3, $events);
            self::assertSame('scope_population_changed', $events[0]->event_type);
            self::assertSame($scopeA, $events[0]->container_id);
            self::assertSame(1, (int) $events[0]->previous_scope_populated);
            self::assertSame(0, (int) $events[0]->scope_populated);
            self::assertSame('appeared_in_cgroup', $events[1]->event_type);
            self::assertSame($scopeB, $events[1]->container_id);
            self::assertSame('no_longer_observed', $events[2]->event_type);
            self::assertSame($scopeA, $events[2]->container_id);
            self::assertSame(15, (int) $events[0]->sample_gap_seconds);
            self::assertSame(30, (int) $events[2]->sample_gap_seconds);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_docker_metadata_only_rows_are_persisted_without_creating_cgroup_transitions(): void
    {
        $now = CarbonImmutable::parse('2026-12-13T13:00:00Z');
        CarbonImmutable::setTestNow($now);
        $containerId = str_repeat('c', 64);
        try {
            $this->containerFixtures = [[
                'container_id' => $containerId,
                'scope_populated' => null,
                'memory_current_bytes' => null,
                'cpu_usage_usec' => null,
                'docker_metadata_available' => true,
                'docker_name' => 'ai-control-center-worker-1',
                'docker_image' => 'ai-control-center-php:local',
                'docker_state' => 'exited',
                'docker_health' => 'not_configured',
                'docker_restart_count' => 2,
                'docker_started_at' => '2026-12-13T12:50:00+00:00',
                'network_rx_bytes_total' => 123456,
                'network_tx_bytes_total' => 654321,
            ]];

            self::assertSame(0, Artisan::call('telemetry:collect', ['--once' => true]), Artisan::output());

            $sample = DB::table('container_samples')->where('container_id', $containerId)->first();
            self::assertNotNull($sample);
            self::assertSame('ai-control-center-worker-1', $sample->docker_name);
            self::assertSame('ai-control-center-php:local', $sample->docker_image);
            self::assertSame('exited', $sample->docker_state);
            self::assertSame(2, (int) $sample->docker_restart_count);
            self::assertSame(123456, (int) $sample->network_rx_bytes_total);
            self::assertNull($sample->scope_populated);
            self::assertSame(0, (int) DB::table('container_scope_snapshots')->value('scope_count'));
            self::assertSame(0, DB::table('container_scope_events')->count());
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    private function hostAgentResponse(string $path): array
    {
        return match (parse_url($path, PHP_URL_PATH)) {
            '/v1/system' => ['data' => [
                'hostname' => 'isolated-test-host',
                'cpu' => [
                    'user_percent' => 12.5, 'system_percent' => 6.25, 'idle_percent' => 79,
                    'iowait_percent' => 2, 'steal_percent' => 0.25,
                    'per_core' => [['core' => 0, 'usage' => 21.5, 'frequency_mhz' => 3200, 'temperature_c' => 44]],
                ],
                'vm_counters' => ['swap_in_bytes_total' => 8192, 'swap_out_bytes_total' => 16384, 'oom_kill_total' => 1],
                'thread_count' => 2, 'memory' => [], 'disk' => [], 'load' => [],
            ]],
            '/v1/gpus' => ['data' => [[
                'uuid' => 'GPU-isolated-test', 'index' => 0, 'name' => 'Synthetic test fixture GPU',
                'temperature' => 35, 'memory_total' => 8192, 'memory_used' => 256,
            ]]],
            '/v1/model-request-events' => ['data' => $this->requestEventsFixture],
            '/v1/journal/events', '/v1/kernel-events' => [
                'data' => ['entries' => [], 'next_cursor' => 's=1;i=2;b=boot;m=3;t=4;x=5'],
            ],
            '/v1/gpu-processes' => ['data' => [
                [
                    'gpu_uuid' => 'GPU-isolated-test', 'gpu_bus_id' => '0000:01:00.0', 'pid' => 1234,
                    'process_name' => 'llama-server', 'used_memory_mib' => null, 'gpu_utilization_percent' => 42.5,
                    'boot_id' => 'isolated-test-boot', 'process_start_ticks' => 98765,
                    'process_started_at' => '2026-12-13T10:00:00+00:00', 'service_unit' => 'ai-llama-server.service',
                    'container_id' => null,
                ],
                [
                    'gpu_uuid' => 'GPU-isolated-test', 'gpu_bus_id' => '0000:01:00.0', 'pid' => 1235,
                    'process_name' => 'python', 'used_memory_mib' => null, 'gpu_utilization_percent' => 101,
                    'boot_id' => 'isolated-test-boot', 'process_start_ticks' => 98766,
                    'process_started_at' => '2026-12-13T10:01:00+00:00', 'service_unit' => null,
                    'container_id' => null,
                ],
            ]],
            '/v1/services' => ['data' => []],
            '/v1/container-cgroups' => ['data' => $this->containerFixtures],
            default => throw new \RuntimeException('Unexpected Host Agent route in isolated test.'),
        };
    }
}
