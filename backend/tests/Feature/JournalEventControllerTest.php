<?php

namespace Tests\Feature;

use App\Console\Commands\CollectTelemetryCommand;
use App\Http\Controllers\JournalEventController;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class JournalEventControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public function test_it_returns_only_safe_journal_metadata_for_the_latest_server(): void
    {
        $now = CarbonImmutable::now('UTC');
        $olderServer = '123e4567-e89b-12d3-a456-426614174000';
        $currentServer = '123e4567-e89b-12d3-a456-426614174001';
        foreach ([[$olderServer, $now->subMinutes(10)], [$currentServer, $now]] as [$serverId, $seenAt]) {
            DB::table('telemetry_servers')->insert([
                'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $seenAt,
                'last_seen_at' => $seenAt, 'created_at' => $seenAt, 'updated_at' => $seenAt,
            ]);
        }

        foreach ([[$olderServer, 'other.service'], [$currentServer, 'ai-llama-server.service']] as [$serverId, $unit]) {
            DB::table('journal_events')->insert([
                'server_id' => $serverId, 'event_key' => hash('sha256', $serverId),
                'occurred_at' => $now->format('Y-m-d H:i:s.u'), 'observed_at' => $now->format('Y-m-d H:i:s.u'),
                'source_unit' => $unit, 'priority' => 3, 'severity' => 'error', 'event_code' => 'journal.priority.3',
                'message_id' => null, 'errno' => null, 'journal_cursor' => 's=private-cursor',
                'created_at' => $now->format('Y-m-d H:i:s.u'), 'updated_at' => $now->format('Y-m-d H:i:s.u'),
            ]);
        }

        $response = (new JournalEventController)->index(Request::create('/api/telemetry/journal/events', 'GET', [
            'from' => $now->subHour()->toIso8601String(), 'to' => $now->addMinute()->toIso8601String(),
        ]))->getData(true);

        self::assertCount(1, $response['data']);
        self::assertSame('ai-llama-server.service', $response['data'][0]['source_unit']);
        self::assertSame('error', $response['data'][0]['severity']);
        self::assertFalse($response['meta']['message_payload_included']);
        self::assertStringNotContainsString('private-cursor', json_encode($response, JSON_THROW_ON_ERROR));
        self::assertSame([
            'occurred_at', 'observed_at', 'source_unit', 'priority', 'severity', 'event_code', 'message', 'message_id', 'errno',
        ], array_keys($response['data'][0]));
    }

    public function test_docker_log_event_is_rendered_from_metadata_without_raw_message(): void
    {
        $now = CarbonImmutable::now('UTC');
        $serverId = '123e4567-e89b-12d3-a456-426614174099';
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $now,
            'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('journal_events')->insert([
            'server_id' => $serverId, 'event_key' => hash('sha256', 'normalized-container-log'),
            'occurred_at' => $now->format('Y-m-d H:i:s.u'), 'observed_at' => $now->format('Y-m-d H:i:s.u'),
            'source_unit' => 'docker:ai-control-center-backend-1', 'priority' => 3, 'severity' => 'error',
            'event_code' => 'container.error', 'message_id' => null, 'errno' => null,
            'journal_cursor' => 'docker_'.str_repeat('a', 64), 'created_at' => $now->format('Y-m-d H:i:s.u'),
            'updated_at' => $now->format('Y-m-d H:i:s.u'),
        ]);

        $response = (new JournalEventController)->index(Request::create('/api/telemetry/journal/events', 'GET', [
            'from' => $now->subMinute()->toIso8601String(), 'to' => $now->addMinute()->toIso8601String(),
        ]))->getData(true);

        self::assertSame('docker:ai-control-center-backend-1', $response['data'][0]['source_unit']);
        self::assertSame('container.error', $response['data'][0]['event_code']);
        self::assertSame('Контейнер ai-control-center-backend-1 сообщил ошибку; исходная строка удалена после классификации.', $response['data'][0]['message']);
        self::assertStringNotContainsString('secret', json_encode($response, JSON_THROW_ON_ERROR));
    }

    public function test_collector_persists_idempotent_metadata_and_advances_the_durable_cursor(): void
    {
        $now = CarbonImmutable::now('UTC');
        $serverId = '123e4567-e89b-12d3-a456-426614174002';
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $now,
            'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $entryCursor = 's=entry;i=1;b=boot;m=2;t=3;x=4';
        $nextCursor = 's=entry;i=2;b=boot;m=3;t=4;x=5';
        $record = [
            'server_id' => $serverId,
            'sampled_at' => $now->format('Y-m-d H:i:s.u'),
            'data' => [
                'next_cursor' => $nextCursor,
                'entries' => [[
                    'cursor' => $entryCursor, 'observed_at' => $now->toIso8601String(),
                    'unit' => 'ai-llama-server.service', 'priority' => 3,
                    'message_id' => '0123456789abcdef0123456789abcdef', 'errno' => 5,
                    'message' => 'Authorization: Bearer must-never-be-stored',
                ], [
                    'cursor' => 'docker_'.str_repeat('c', 64), 'observed_at' => $now->toIso8601String(),
                    'unit' => 'docker:ai-control-center-backend-1', 'priority' => 3,
                    'event_code' => 'container.error', 'message_id' => null, 'errno' => null,
                ]],
            ],
        ];
        $command = new CollectTelemetryCommand;
        $persist = new \ReflectionMethod($command, 'persistJournalEvents');
        $persist->setAccessible(true);
        $persist->invoke($command, $record, $now->format('Y-m-d H:i:s.u'));
        $persist->invoke($command, $record, $now->format('Y-m-d H:i:s.u'));

        self::assertSame(2, DB::table('journal_events')->count());
        self::assertSame($nextCursor, DB::table('telemetry_journal_cursors')->value('cursor'));
        self::assertSame(3, (int) DB::table('journal_events')->value('priority'));
        self::assertFalse(Schema::hasColumn('journal_events', 'message'));
        self::assertSame('container.error', DB::table('journal_events')->where('source_unit', 'docker:ai-control-center-backend-1')->value('event_code'));
    }

    public function test_kernel_event_ingestion_stores_only_normalized_xid_and_exposes_a_safe_message(): void
    {
        $now = CarbonImmutable::now('UTC');
        $serverId = '123e4567-e89b-12d3-a456-426614174003';
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $now,
            'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $record = [
            'server_id' => $serverId, 'sampled_at' => $now->format('Y-m-d H:i:s.u'),
            'data' => [
                'next_cursor' => 's=kernel;i=3;b=boot;m=4;t=5;x=6',
                'entries' => [
                    [
                        'cursor' => 's=kernel;i=1;b=boot;m=2;t=3;x=4',
                        'observed_at' => $now->toIso8601String(), 'event_code' => 'nvidia.xid.79@0000:03:00',
                        'severity' => 'error', 'priority' => 3,
                    ],
                    [
                        'cursor' => 's=kernel;i=2;b=boot;m=3;t=4;x=5',
                        'observed_at' => $now->addSeconds(1)->toIso8601String(), 'event_code' => 'kernel.oom_kill',
                        'severity' => 'critical', 'priority' => 2,
                        'message' => 'Out of memory: Killed process 1234 (llama-server) secret=must-not-be-persisted',
                    ],
                ],
            ],
        ];
        $command = new CollectTelemetryCommand;
        $persist = new \ReflectionMethod($command, 'persistKernelEvents');
        $persist->setAccessible(true);
        $persist->invoke($command, $record, $now->format('Y-m-d H:i:s.u'));

        $response = (new JournalEventController)->index(Request::create('/api/telemetry/journal/events', 'GET', [
            'from' => $now->subMinute()->toIso8601String(), 'to' => $now->addMinute()->toIso8601String(), 'unit' => 'kernel',
        ]))->getData(true);
        self::assertCount(2, $response['data']);
        $events = collect($response['data'])->keyBy('event_code');
        self::assertStringContainsString('NVIDIA Xid 79', $events['nvidia.xid.79@0000:03:00']['message']);
        self::assertStringContainsString('0000:03:00', $events['nvidia.xid.79@0000:03:00']['message']);
        self::assertSame('critical', $events['kernel.oom_kill']['severity']);
        self::assertStringContainsString('OOM Killer', $events['kernel.oom_kill']['message']);
        self::assertStringNotContainsString('llama-server', json_encode($response, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('secret=must-not-be-persisted', json_encode($response, JSON_THROW_ON_ERROR));
        self::assertFalse($response['meta']['message_payload_included']);
        self::assertSame('s=kernel;i=3;b=boot;m=4;t=5;x=6', DB::table('telemetry_journal_cursors')->where('source', 'kernel-journal')->value('cursor'));
    }

    public function test_search_filters_only_safe_normalized_metadata(): void
    {
        $now = CarbonImmutable::now('UTC');
        $serverId = '123e4567-e89b-12d3-a456-426614174004';
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $now,
            'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        foreach ([
            ['nvidia.xid.79@0000:03:00', '11111111111111111111111111111111', 's=kernel;i=3;b=boot;m=4;t=5;x=6'],
            ['journal.priority.4', '22222222222222222222222222222222', 's=kernel;i=4;b=boot;m=5;t=6;x=7'],
        ] as [$eventCode, $messageId, $cursor]) {
            DB::table('journal_events')->insert([
                'server_id' => $serverId, 'event_key' => hash('sha256', $eventCode),
                'occurred_at' => $now, 'observed_at' => $now,
                'source_unit' => 'kernel', 'priority' => 3, 'severity' => 'error', 'event_code' => $eventCode,
                'message_id' => $messageId, 'errno' => null, 'journal_cursor' => $cursor,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $response = (new JournalEventController)->index(Request::create('/api/telemetry/journal/events', 'GET', [
            'from' => $now->subMinute()->toIso8601String(), 'to' => $now->addMinute()->toIso8601String(), 'q' => 'xid.79',
        ]))->getData(true);

        self::assertCount(1, $response['data']);
        self::assertSame('nvidia.xid.79@0000:03:00', $response['data'][0]['event_code']);
        self::assertSame('xid.79', $response['meta']['search']);
        self::assertSame(['source_unit', 'event_code', 'message_id'], $response['meta']['search_fields']);
        self::assertFalse($response['meta']['message_payload_included']);
    }

    public function test_full_range_export_is_authenticated_filtered_streaming_and_formula_safe(): void
    {
        $now = CarbonImmutable::now('UTC');
        $serverId = '123e4567-e89b-12d3-a456-426614174009';
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $now,
            'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        foreach ([['journal.priority.3', 'error'], ['=1+1', 'warning']] as [$eventCode, $severity]) {
            DB::table('journal_events')->insert([
                'server_id' => $serverId, 'event_key' => hash('sha256', $eventCode),
                'occurred_at' => $now, 'observed_at' => $now, 'source_unit' => 'kernel',
                'priority' => 3, 'severity' => $severity, 'event_code' => $eventCode,
                'message_id' => null, 'errno' => null, 'journal_cursor' => 'private-cursor',
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $this->get('/api/telemetry/journal/events/export?format=json')->assertUnauthorized();
        $this->actingAs($this->makeUser(), 'sanctum');
        $json = $this->get('/api/telemetry/journal/events/export?'.http_build_query([
            'format' => 'json', 'from' => $now->subMinute()->toIso8601String(),
            'to' => $now->addMinute()->toIso8601String(), 'severity' => 'error',
        ]))->assertOk()->assertHeader('content-type', 'application/json; charset=UTF-8');
        $records = json_decode($json->streamedContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(1, $records);
        self::assertSame('journal.priority.3', $records[0]['event_code']);
        self::assertArrayNotHasKey('journal_cursor', $records[0]);

        $csv = $this->get('/api/telemetry/journal/events/export?'.http_build_query([
            'format' => 'csv', 'from' => $now->subMinute()->toIso8601String(),
            'to' => $now->addMinute()->toIso8601String(), 'q' => '=1+1',
        ]))->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $content = $csv->streamedContent();
        self::assertStringContainsString("'=1+1", $content);
        self::assertStringNotContainsString('private-cursor', $content);
        self::assertFalse(Schema::hasColumn('journal_events', 'message'));
    }

    private function makeUser(): User
    {
        return User::create([
            'name' => 'Journal Export Tester', 'email' => 'journal-export@example.test',
            'password' => Hash::make('test-only-password'), 'role' => 'admin',
        ]);
    }
}
