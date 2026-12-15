<?php

namespace App\Console\Commands;

use App\Services\TelemetryRetentionPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class PruneTelemetryCommand extends Command
{
    protected $signature = 'telemetry:prune {--once : Remove one bounded batch from each expired telemetry table}';

    protected $description = 'Apply telemetry retention without touching application or model data.';

    private const RAW_TABLES = [
        ['system_samples', 'sampled_at'], ['gpu_samples', 'sampled_at'], ['network_samples', 'sampled_at'],
        ['disk_samples', 'sampled_at'], ['filesystem_samples', 'sampled_at'], ['cpu_core_samples', 'sampled_at'], ['service_samples', 'sampled_at'], ['container_samples', 'sampled_at'],
        ['container_scope_snapshots', 'sampled_at'], ['container_scope_events', 'observed_at'], ['gpu_process_snapshots', 'sampled_at'],
        ['gpu_process_samples', 'sampled_at'],
    ];

    public function handle(): int
    {
        $directory = storage_path('app/telemetry');
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            $this->error('Telemetry lock directory is unavailable.');

            return self::FAILURE;
        }
        $lock = fopen($directory.'/prune.lock', 'c');
        if (! is_resource($lock) || ! flock($lock, LOCK_EX | LOCK_NB)) {
            $this->line('Another telemetry retention run is active.');

            return self::SUCCESS;
        }

        $deleted = [];
        $batch = max(100, min(5000, (int) config('telemetry.delete_batch_rows', 1000)));
        $now = CarbonImmutable::now('UTC');
        try {
            $retention = app(TelemetryRetentionPolicy::class)->current();
            $rawCutoff = $now->subDays($retention['raw_days'])->format('Y-m-d H:i:s');
            foreach (self::RAW_TABLES as [$table, $timeColumn]) {
                $deleted[$table] = $this->deleteBatch($table, $timeColumn, $rawCutoff, $batch);
            }

            $modelSampleCutoff = $now->subDays($retention['model_sample_days'])->format('Y-m-d H:i:s');
            $deleted['model_runtime_samples'] = $this->deleteBatch('model_runtime_samples', 'sampled_at', $modelSampleCutoff, $batch);
            $deleted['database_size_samples'] = $this->deleteBatch('database_size_samples', 'sampled_at', $now->subDays($retention['storage_sample_days'])->format('Y-m-d H:i:s'), $batch);
            $deleted['directory_size_samples'] = $this->deleteBatch('directory_size_samples', 'sampled_at', $now->subDays($retention['storage_sample_days'])->format('Y-m-d H:i:s'), $batch);

            $processCutoff = $now->subDays($retention['process_days'])->format('Y-m-d H:i:s');
            $deleted['gpu_process_lifecycles'] = DB::table('gpu_process_lifecycles')->whereNotNull('ended_observed_at')
                ->where('ended_observed_at', '<', $processCutoff)->orderBy('id')->limit($batch)->delete();
            $modelEventCutoff = $now->subDays($retention['model_event_days'])->format('Y-m-d H:i:s');
            $deleted['model_lifecycle_events'] = DB::table('model_lifecycle_events')->where('observed_at', '<', $modelEventCutoff)
                ->orderBy('id')->limit($batch)->delete();

            $journalCutoff = $now->subDays($retention['journal_days'])->format('Y-m-d H:i:s');
            $deleted['journal_events'] = DB::table('journal_events')->where('occurred_at', '<', $journalCutoff)
                ->orderBy('id')->limit($batch)->delete();
            $requestCutoff = $now->subDays($retention['request_days'])->format('Y-m-d H:i:s');
            $deleted['llm_requests'] = $this->deleteBatch('llm_requests', 'started_at', $requestCutoff, $batch);
            $incidentCutoff = $now->subDays($retention['incident_days'])->format('Y-m-d H:i:s');
            $deleted['alert_incidents'] = DB::table('alert_incidents')->where('status', 'recovered')->where('recovered_at', '<', $incidentCutoff)
                ->orderBy('id')->limit($batch)->delete();

            foreach ($retention['rollup_days'] as $seconds => $days) {
                $cutoff = $now->subDays(max(1, (int) $days))->format('Y-m-d H:i:s');
                $deleted['rollup_'.$seconds] = DB::table('telemetry_rollups')->where('bucket_seconds', (int) $seconds)
                    ->where('bucket_at', '<', $cutoff)->orderBy('id')->limit($batch)->delete();
            }

            Log::info('Telemetry retention batch completed.', ['deleted_rows' => $deleted]);
            $this->line('Expired telemetry rows removed in bounded batches: '.array_sum($deleted));

            return self::SUCCESS;
        } catch (Throwable $exception) {
            Log::error('Telemetry retention failed.', ['exception' => $exception::class]);
            $this->error('Telemetry retention failed (details recorded without payloads).');

            return self::FAILURE;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function deleteBatch(string $table, string $timeColumn, string $cutoff, int $batch): int
    {
        return DB::table($table)->where($timeColumn, '<', $cutoff)->orderBy('id')->limit($batch)->delete();
    }
}
