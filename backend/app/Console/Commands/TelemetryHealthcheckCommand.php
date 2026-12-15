<?php

namespace App\Console\Commands;

use App\Services\TelemetrySpool;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

class TelemetryHealthcheckCommand extends Command
{
    protected $signature = 'telemetry:healthcheck';

    protected $description = 'Check that the persistent telemetry collector heartbeat is recent.';

    public function handle(): int
    {
        $status = (new TelemetrySpool(
            storage_path('app/telemetry'),
            max(4096, (int) env('TELEMETRY_SPOOL_MAX_BYTES', 16_777_216)),
        ))->status();
        $updatedAt = $status['updated_at'] ?? null;
        if (! is_string($updatedAt) || $updatedAt === '') {
            $this->error('Telemetry collector has not written a heartbeat.');

            return self::FAILURE;
        }

        try {
            $age = CarbonImmutable::parse($updatedAt)->diffInSeconds(now('UTC'), false);
        } catch (Throwable) {
            $this->error('Telemetry collector heartbeat is invalid.');

            return self::FAILURE;
        }

        $maxAge = max(45, 3 * max(2, (int) env('TELEMETRY_INTERVAL_SECONDS', 5)));
        if ($age < -15 || $age > $maxAge) {
            $this->error('Telemetry collector heartbeat is stale.');

            return self::FAILURE;
        }

        if (($status['status'] ?? null) !== 'healthy'
            || (int) ($status['queued_snapshots'] ?? 0) > 0
            || (int) ($status['db_consecutive_errors'] ?? 0) > 0) {
            $this->error('Telemetry collector is active but has not fully persisted its queue.');

            return self::FAILURE;
        }

        $this->line('Telemetry collector heartbeat age: '.max(0, $age).'s; status='.($status['status'] ?? 'unknown'));

        return self::SUCCESS;
    }
}
