<?php

namespace Tests\Unit;

use App\Services\TelemetrySpool;
use Illuminate\Support\Str;
use Tests\TestCase;

class TelemetrySpoolTest extends TestCase
{
    private string $directory;

    private TelemetrySpool $spool;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/telemetry-spool-'.Str::uuid();
        $this->spool = new TelemetrySpool($this->directory, 4096);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $path) {
            @unlink($path);
        }
        @rmdir($this->directory);
        parent::tearDown();
    }

    public function test_it_replays_and_acknowledges_only_the_committed_prefix(): void
    {
        $this->spool->append($this->record('system', ['hostname' => 'host-a']));
        $this->spool->append($this->record('gpus', [['uuid' => 'GPU-a'], ['uuid' => 'GPU-b']]));

        $batch = $this->spool->readBatch(1);
        $this->assertCount(1, $batch['records']);
        $this->assertSame('system', $batch['records'][0]['type']);
        $this->spool->acknowledge($batch['consumed_bytes']);

        $remaining = $this->spool->readBatch(10);
        $this->assertCount(1, $remaining['records']);
        $this->assertSame('gpus', $remaining['records'][0]['type']);
        $this->assertSame(1, $this->spool->stats()['queued_snapshots']);
    }

    public function test_it_keeps_queue_bounded_and_counts_dropped_measurements(): void
    {
        $this->spool->append($this->record('gpus', array_fill(0, 3, ['value' => str_repeat('a', 1300)])));
        $dropped = $this->spool->append($this->record('system', ['value' => str_repeat('b', 1300)]));

        $this->assertSame(3, $dropped);
        $this->assertLessThanOrEqual(4096, $this->spool->stats()['queued_bytes']);
        $remaining = $this->spool->readBatch(10);
        $this->assertCount(1, $remaining['records']);
        $this->assertSame('system', $remaining['records'][0]['type']);
    }

    public function test_it_drops_invalid_timestamps_before_they_enter_the_queue(): void
    {
        $record = $this->record('system', ['hostname' => 'host-a']);
        $record['sampled_at'] = '2026-02-31 12:00:00.000000';

        $this->assertSame(1, $this->spool->append($record));
        $this->assertSame(0, $this->spool->stats()['queued_snapshots']);
    }

    public function test_it_discards_corrupt_legacy_timestamp_lines_and_counts_them(): void
    {
        $invalid = $this->record('system', ['hostname' => 'bad']);
        $invalid['sampled_at'] = 'not-a-date';
        $valid = $this->record('system', ['hostname' => 'host-a']);
        file_put_contents($this->directory.'/queue.jsonl', json_encode($invalid)."\n".json_encode($valid)."\n");

        $batch = $this->spool->readBatch(10);

        $this->assertSame(1, $batch['invalid_records']);
        $this->assertSame(1, count($batch['records']));
        $this->assertSame('host-a', $batch['records'][0]['data']['hostname']);
        $this->assertSame(strlen(json_encode($invalid)."\n".json_encode($valid)."\n"), $batch['consumed_bytes']);
    }

    public function test_it_accepts_exact_utc_sql_and_iso_timestamps(): void
    {
        foreach (['2026-12-12 12:00:00.000000', '2026-12-12 12:00:00', '2026-12-12T12:00:00.000000Z'] as $timestamp) {
            $record = $this->record('system', ['hostname' => 'host-a']);
            $record['sampled_at'] = $timestamp;
            $this->assertSame(0, $this->spool->append($record));
        }

        $this->assertSame(3, $this->spool->stats()['queued_snapshots']);
    }

    public function test_server_identity_and_local_status_survive_new_instances(): void
    {
        $id = $this->spool->serverId();
        $this->spool->updateStatus(['status' => 'healthy', 'persisted_snapshots' => 12]);

        $another = new TelemetrySpool($this->directory, 4096);
        $this->assertSame($id, $another->serverId());
        $this->assertSame('healthy', $another->status()['status']);
        $this->assertSame(12, $another->status()['persisted_snapshots']);
    }

    private function record(string $type, array $data): array
    {
        return [
            'type' => $type,
            'server_id' => '123e4567-e89b-12d3-a456-426614174000',
            'sampled_at' => '2026-12-12 12:00:00.000000',
            'data' => $data,
        ];
    }
}
