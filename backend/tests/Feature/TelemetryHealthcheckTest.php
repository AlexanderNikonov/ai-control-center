<?php

namespace Tests\Feature;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class TelemetryHealthcheckTest extends TestCase
{
    private string $originalStorage;

    private string $testStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalStorage = storage_path();
        $this->testStorage = sys_get_temp_dir().'/cc-telemetry-healthcheck-'.bin2hex(random_bytes(8));
        app()->useStoragePath($this->testStorage);
    }

    protected function tearDown(): void
    {
        app()->useStoragePath($this->originalStorage);
        File::deleteDirectory($this->testStorage);
        parent::tearDown();
    }

    public function test_recent_healthy_and_drained_collector_passes(): void
    {
        $this->writeStatus(['status' => 'healthy', 'queued_snapshots' => 0, 'db_consecutive_errors' => 0]);

        self::assertSame(Command::SUCCESS, Artisan::call('telemetry:healthcheck'));
    }

    public function test_recent_heartbeat_does_not_hide_a_recovering_queue(): void
    {
        $this->writeStatus(['status' => 'recovering', 'queued_snapshots' => 12, 'db_consecutive_errors' => 0]);

        self::assertSame(Command::FAILURE, Artisan::call('telemetry:healthcheck'));
    }

    public function test_healthy_label_does_not_hide_queued_rows_or_database_errors(): void
    {
        $this->writeStatus(['status' => 'healthy', 'queued_snapshots' => 1, 'db_consecutive_errors' => 0]);
        self::assertSame(Command::FAILURE, Artisan::call('telemetry:healthcheck'));

        $this->writeStatus(['status' => 'degraded', 'queued_snapshots' => 0, 'db_consecutive_errors' => 1]);
        self::assertSame(Command::FAILURE, Artisan::call('telemetry:healthcheck'));
    }

    private function writeStatus(array $changes): void
    {
        $directory = storage_path('app/telemetry');
        File::ensureDirectoryExists($directory, 0700, true);
        File::put($directory.'/status.json', json_encode(array_merge([
            'updated_at' => now('UTC')->toIso8601String(),
            'status' => 'healthy',
            'queued_snapshots' => 0,
            'db_consecutive_errors' => 0,
        ], $changes), JSON_THROW_ON_ERROR));
    }
}
