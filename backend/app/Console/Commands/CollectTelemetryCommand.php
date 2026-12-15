<?php

namespace App\Console\Commands;

use App\Services\HostAgentReader;
use App\Services\LlamaRouterReader;
use App\Services\TelemetrySpool;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class CollectTelemetryCommand extends Command
{
    protected $signature = 'telemetry:collect {--once : Collect one cycle and exit}';

    protected $description = 'Collect read-only host telemetry continuously and persist it independently of web clients.';

    private const GPU_MEMORY_MIB = 1_048_576;

    public function handle(HostAgentReader $hostAgent, LlamaRouterReader $router): int
    {
        $directory = storage_path('app/telemetry');
        $spool = new TelemetrySpool(
            $directory,
            max(4096, (int) env('TELEMETRY_SPOOL_MAX_BYTES', 16_777_216)),
        );
        $lock = fopen($directory.'/collector.lock', 'c');
        if (! is_resource($lock) || ! flock($lock, LOCK_EX | LOCK_NB)) {
            $this->error('Another telemetry collector holds the singleton lock.');

            return self::FAILURE;
        }

        @chmod($directory.'/collector.lock', 0600);
        $serverId = $spool->serverId();
        $intervalFallback = max(5, min(30, (int) env('TELEMETRY_INTERVAL_SECONDS', 5)));
        $interval = $this->collectionIntervalSeconds($intervalFallback);
        $intervalCheckedAt = microtime(true);
        $serviceInterval = max(10, min(300, (int) env('TELEMETRY_SERVICES_INTERVAL_SECONDS', 30)));
        $processInterval = max(5, min(120, (int) env('TELEMETRY_PROCESSES_INTERVAL_SECONDS', 10)));
        $modelInterval = $this->modelSampleIntervalSeconds();
        $directorySizeInterval = $this->directorySizeIntervalSeconds();
        $containerInterval = max(10, min(120, (int) env('TELEMETRY_CONTAINERS_INTERVAL_SECONDS', 15)));
        $journalInterval = max(10, min(300, (int) env('TELEMETRY_JOURNAL_INTERVAL_SECONDS', 15)));
        $requestEventInterval = max(2, min(30, (int) env('TELEMETRY_LLM_REQUEST_INTERVAL_SECONDS', 5)));
        $batchLimit = max(10, min(500, (int) env('TELEMETRY_MAX_BATCH_RECORDS', 100)));
        $lastServiceCapture = 0.0;
        $lastProcessCapture = 0.0;
        $lastModelCapture = 0.0;
        $lastContainerCapture = 0.0;
        $lastJournalCapture = 0.0;
        $lastRequestEventCapture = 0.0;
        // Let services settle after boot before the first low-priority directory walk.
        $lastDirectorySizeCapture = microtime(true) - $directorySizeInterval + min(900, $directorySizeInterval);
        $once = (bool) $this->option('once');

        $this->line('Telemetry collector started; interval='.$interval.'s, server='.$serverId);
        try {
            do {
                if (microtime(true) - $intervalCheckedAt >= 30) {
                    $interval = $this->collectionIntervalSeconds($intervalFallback);
                    $intervalCheckedAt = microtime(true);
                }
                $cycleStart = microtime(true);
                $sampledAt = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
                $records = [];
                $errors = [];

                try {
                    $envelope = $hostAgent->get('/v1/system');
                    $system = $envelope['data'] ?? null;
                    if (! is_array($system) || empty($system['hostname'])) {
                        throw new \RuntimeException('system_payload_invalid');
                    }
                    $records[] = [
                        'type' => 'system', 'server_id' => $serverId, 'sampled_at' => $sampledAt,
                        'data' => $system,
                    ];
                } catch (Throwable $exception) {
                    $errors[] = 'system:'.$exception::class;
                }

                try {
                    $envelope = $hostAgent->get('/v1/gpus');
                    $gpus = $envelope['data'] ?? null;
                    if (! is_array($gpus) || $gpus === []) {
                        throw new \RuntimeException('gpu_payload_empty');
                    }
                    $records[] = [
                        'type' => 'gpus', 'server_id' => $serverId, 'sampled_at' => $sampledAt,
                        'data' => $gpus,
                    ];
                } catch (Throwable $exception) {
                    $errors[] = 'gpus:'.$exception::class;
                }

                $now = microtime(true);
                if ($now - $lastRequestEventCapture >= $requestEventInterval) {
                    try {
                        $localCursor = $spool->status()['model_request_journal_cursor'] ?? null;
                        $requestCursor = is_string($localCursor) && $localCursor !== '' ? $localCursor : null;
                        if ($requestCursor === null) {
                            $requestCursor = DB::table('telemetry_journal_cursors')
                                ->where('server_id', $serverId)->where('source', 'model-request-journal')->value('cursor');
                        }
                        $query = ['limit' => 100];
                        if (is_string($requestCursor) && $requestCursor !== '') {
                            $query['cursor'] = $requestCursor;
                        }
                        $envelope = $hostAgent->get('/v1/model-request-events?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
                        $requestEvents = $envelope['data'] ?? null;
                        if (! is_array($requestEvents) || ! isset($requestEvents['entries'], $requestEvents['next_cursor']) || ! is_array($requestEvents['entries'])) {
                            throw new \RuntimeException('llm_request_event_payload_invalid');
                        }
                        $records[] = [
                            'type' => 'llm_request_events', 'server_id' => $serverId, 'sampled_at' => $sampledAt,
                            // Sanitize before adding the payload to the persistent write-ahead spool.
                            'data' => $this->safeLlmRequestEventPayload($requestEvents),
                        ];
                    } catch (Throwable $exception) {
                        $errors[] = 'llm_request_events:'.$exception::class;
                    }
                    $lastRequestEventCapture = $now;
                }

                if ($now - $lastServiceCapture >= $serviceInterval) {
                    try {
                        $envelope = $hostAgent->get('/v1/services');
                        $services = $envelope['data'] ?? null;
                        if (! is_array($services)) {
                            throw new \RuntimeException('services_payload_invalid');
                        }
                        $records[] = [
                            'type' => 'services', 'server_id' => $serverId, 'sampled_at' => $sampledAt,
                            'data' => $services,
                        ];
                    } catch (Throwable $exception) {
                        $errors[] = 'services:'.$exception::class;
                    }
                    $lastServiceCapture = $now;
                }

                if ($now - $lastContainerCapture >= $containerInterval) {
                    try {
                        $envelope = $hostAgent->get('/v1/container-cgroups');
                        $containers = $envelope['data'] ?? null;
                        if (! is_array($containers)) {
                            throw new \RuntimeException('container_cgroup_payload_invalid');
                        }
                        $records[] = [
                            'type' => 'containers', 'server_id' => $serverId, 'sampled_at' => $sampledAt,
                            'data' => $containers,
                        ];
                    } catch (Throwable $exception) {
                        $errors[] = 'containers:'.$exception::class;
                    }
                    $lastContainerCapture = $now;
                }

                if ($now - $lastJournalCapture >= $journalInterval) {
                    try {
                        $localJournalCursor = $spool->status()['journal_cursor'] ?? null;
                        $journalCursor = is_string($localJournalCursor) && $localJournalCursor !== '' ? $localJournalCursor : null;
                        if ($journalCursor === null) {
                            $journalCursor = DB::table('telemetry_journal_cursors')
                                ->where('server_id', $serverId)->where('source', 'systemd-journal')->value('cursor');
                        }
                        $query = ['limit' => 100];
                        if (is_string($journalCursor) && $journalCursor !== '') {
                            $query['cursor'] = $journalCursor;
                        }
                        $envelope = $hostAgent->get('/v1/journal/events?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
                        $journal = $envelope['data'] ?? null;
                        if (! is_array($journal) || ! isset($journal['entries']) || ! is_array($journal['entries'])) {
                            throw new \RuntimeException('journal_payload_invalid');
                        }
                        $records[] = [
                            'type' => 'journal', 'server_id' => $serverId, 'sampled_at' => $sampledAt,
                            'data' => $journal,
                        ];
                    } catch (Throwable $exception) {
                        $errors[] = 'journal:'.$exception::class;
                    }
                    try {
                        $localKernelCursor = $spool->status()['kernel_journal_cursor'] ?? null;
                        $kernelCursor = is_string($localKernelCursor) && $localKernelCursor !== '' ? $localKernelCursor : null;
                        if ($kernelCursor === null) {
                            $kernelCursor = DB::table('telemetry_journal_cursors')
                                ->where('server_id', $serverId)->where('source', 'kernel-journal')->value('cursor');
                        }
                        $query = ['limit' => 100];
                        if (is_string($kernelCursor) && $kernelCursor !== '') {
                            $query['cursor'] = $kernelCursor;
                        }
                        $envelope = $hostAgent->get('/v1/kernel-events?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
                        $kernelEvents = $envelope['data'] ?? null;
                        if (! is_array($kernelEvents) || ! isset($kernelEvents['entries']) || ! is_array($kernelEvents['entries'])) {
                            throw new \RuntimeException('kernel_event_payload_invalid');
                        }
                        $records[] = [
                            'type' => 'kernel_events', 'server_id' => $serverId, 'sampled_at' => $sampledAt,
                            'data' => $kernelEvents,
                        ];
                    } catch (Throwable $exception) {
                        $errors[] = 'kernel_events:'.$exception::class;
                    }
                    $lastJournalCapture = $now;
                }

                if ($now - $lastProcessCapture >= $processInterval) {
                    try {
                        $envelope = $hostAgent->get('/v1/gpu-processes');
                        $processes = $envelope['data'] ?? null;
                        if (! is_array($processes)) {
                            throw new \RuntimeException('gpu_process_payload_invalid');
                        }
                        $records[] = [
                            'type' => 'gpu_processes', 'server_id' => $serverId, 'sampled_at' => $sampledAt,
                            'data' => $processes,
                        ];
                    } catch (Throwable $exception) {
                        $errors[] = 'gpu_processes:'.$exception::class;
                    }
                    $lastProcessCapture = $now;
                }

                if ($now - $lastModelCapture >= $modelInterval) {
                    try {
                        $models = $router->snapshot();
                        $records[] = [
                            'type' => 'models', 'server_id' => $serverId, 'sampled_at' => $sampledAt,
                            'data' => $models,
                        ];
                    } catch (Throwable $exception) {
                        $errors[] = 'models:'.$exception::class;
                    }
                    $lastModelCapture = $now;
                }

                if ($now - $lastDirectorySizeCapture >= $directorySizeInterval) {
                    try {
                        $envelope = $hostAgent->get('/v1/storage-sizes');
                        $storageSizes = $envelope['data'] ?? null;
                        if (! is_array($storageSizes) || ! is_array($storageSizes['entries'] ?? null)) {
                            throw new \RuntimeException('storage_size_payload_invalid');
                        }
                        $records[] = [
                            'type' => 'directory_sizes', 'server_id' => $serverId, 'sampled_at' => $sampledAt,
                            'data' => $this->safeDirectorySizePayload($storageSizes),
                        ];
                    } catch (Throwable $exception) {
                        $errors[] = 'directory_sizes:'.$exception::class;
                    }
                    $lastDirectorySizeCapture = $now;
                }

                $dropped = 0;
                $journalCursorAfterSpool = null;
                $kernelJournalCursorAfterSpool = null;
                $modelRequestJournalCursorAfterSpool = null;
                foreach ($records as $record) {
                    try {
                        $recordDropped = $spool->append($record);
                        $dropped += $recordDropped;
                        if (($record['type'] ?? null) === 'journal' && $recordDropped === 0) {
                            $candidate = $record['data']['next_cursor'] ?? null;
                            if (is_string($candidate) && $candidate !== '') {
                                $journalCursorAfterSpool = $candidate;
                            }
                        }
                        if (($record['type'] ?? null) === 'kernel_events' && $recordDropped === 0) {
                            $candidate = $record['data']['next_cursor'] ?? null;
                            if (is_string($candidate) && $candidate !== '') {
                                $kernelJournalCursorAfterSpool = $candidate;
                            }
                        }
                        if (($record['type'] ?? null) === 'llm_request_events' && $recordDropped === 0) {
                            $candidate = $record['data']['next_cursor'] ?? null;
                            if (is_string($candidate) && $candidate !== '') {
                                $modelRequestJournalCursorAfterSpool = $candidate;
                            }
                        }
                    } catch (Throwable $exception) {
                        $errors[] = 'spool:'.$exception::class;
                        break;
                    }
                }

                $local = $spool->status();
                $previousDbFailures = (int) ($local['db_consecutive_errors'] ?? 0);
                $retryAt = (int) ($local['db_retry_after_epoch'] ?? 0);
                $dbError = null;
                $committedRecords = 0;
                $lastSuccessAt = $local['last_success_at'] ?? null;
                $droppedTotal = (int) ($local['dropped_samples'] ?? 0) + $dropped;

                if (time() >= $retryAt) {
                    try {
                        $batch = $spool->readBatch($batchLimit);
                        if ($batch['invalid_records'] > 0) {
                            $droppedTotal += $batch['invalid_records'];
                        }
                        if ($batch['records'] !== []) {
                            $this->persistBatch($batch['records'], $serverId);
                            $spool->acknowledge($batch['consumed_bytes']);
                            $committedRecords = count($batch['records']);
                            foreach ($batch['records'] as $record) {
                                $lastSuccessAt = max((string) $lastSuccessAt, (string) $record['sampled_at']);
                            }
                        } elseif ($batch['invalid_records'] > 0) {
                            $spool->acknowledge($batch['consumed_bytes']);
                        }
                        $previousDbFailures = 0;
                        $retryAt = 0;
                    } catch (Throwable $exception) {
                        $dbError = 'database:'.$exception::class;
                        $previousDbFailures++;
                        $backoff = min(60, 5 * (2 ** min(4, $previousDbFailures - 1)));
                        $retryAt = time() + $backoff;
                        Log::warning('Telemetry batch persistence failed; queue retained.', [
                            'exception' => $exception::class,
                            'retry_in_seconds' => $backoff,
                        ]);
                    }
                }

                if ($dbError !== null) {
                    $errors[] = $dbError;
                }
                $stats = $spool->stats();
                $errors = array_values(array_unique($errors));
                $localErrors = $errors;
                $consecutive = $errors === [] ? 0 : ((int) ($local['consecutive_errors'] ?? 0) + 1);
                $status = $errors !== [] ? 'degraded' : ($stats['queued_snapshots'] > 0 ? 'recovering' : 'healthy');
                $statusData = [
                    'server_id' => $serverId,
                    'status' => $status,
                    'last_attempt_at' => $sampledAt,
                    'last_success_at' => $lastSuccessAt,
                    'last_error_code' => $errors === [] ? null : implode(',', $errors),
                    'consecutive_errors' => $consecutive,
                    'db_consecutive_errors' => $previousDbFailures,
                    'db_retry_after_epoch' => $retryAt,
                    'queued_snapshots' => $stats['queued_snapshots'],
                    'queued_bytes' => $stats['queued_bytes'],
                    'dropped_samples' => $droppedTotal,
                    'persisted_snapshots' => (int) ($local['persisted_snapshots'] ?? 0) + $committedRecords,
                    'last_source_errors' => $localErrors,
                    'journal_cursor' => $journalCursorAfterSpool ?? ($local['journal_cursor'] ?? null),
                    'kernel_journal_cursor' => $kernelJournalCursorAfterSpool ?? ($local['kernel_journal_cursor'] ?? null),
                    'model_request_journal_cursor' => $modelRequestJournalCursorAfterSpool ?? ($local['model_request_journal_cursor'] ?? null),
                    'updated_at' => CarbonImmutable::now('UTC')->format(DATE_ATOM),
                ];
                try {
                    $spool->updateStatus($statusData);
                } catch (Throwable $exception) {
                    Log::error('Telemetry collector local heartbeat update failed.', ['exception' => $exception::class]);
                }

                if ($dbError === null && time() >= $retryAt) {
                    try {
                        DB::table('telemetry_collector_health')->upsert([[
                            'server_id' => $serverId,
                            'status' => $status,
                            'last_attempt_at' => $sampledAt,
                            'last_success_at' => $lastSuccessAt,
                            'last_error_code' => $statusData['last_error_code'],
                            'consecutive_errors' => $consecutive,
                            'queued_snapshots' => $stats['queued_snapshots'],
                            'queued_bytes' => $stats['queued_bytes'],
                            'dropped_samples' => $droppedTotal,
                            'persisted_snapshots' => $statusData['persisted_snapshots'],
                            'updated_at' => $sampledAt,
                        ]], ['server_id'], [
                            'status', 'last_attempt_at', 'last_success_at', 'last_error_code',
                            'consecutive_errors', 'queued_snapshots', 'queued_bytes',
                            'dropped_samples', 'persisted_snapshots', 'updated_at',
                        ]);
                    } catch (Throwable $exception) {
                        $dbError = 'database_health:'.$exception::class;
                        $previousDbFailures++;
                        $backoff = min(60, 5 * (2 ** min(4, $previousDbFailures - 1)));
                        $retryAt = time() + $backoff;
                        Log::warning('Telemetry collector health heartbeat could not be persisted.', [
                            'exception' => $exception::class,
                            'retry_in_seconds' => $backoff,
                        ]);
                        $spool->updateStatus([
                            'status' => 'degraded',
                            'last_error_code' => $dbError,
                            'db_consecutive_errors' => $previousDbFailures,
                            'db_retry_after_epoch' => $retryAt,
                            'updated_at' => CarbonImmutable::now('UTC')->format(DATE_ATOM),
                        ]);
                    }
                }

                if ($once) {
                    if ($dbError !== null) {
                        return self::FAILURE;
                    }

                    return self::SUCCESS;
                }

                $elapsed = microtime(true) - $cycleStart;
                $sleep = max(0.1, $interval - $elapsed);
                usleep((int) ($sleep * 1_000_000));
            } while (true);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function collectionIntervalSeconds(int $fallback): int
    {
        try {
            $stored = DB::table('settings')->where('key', 'telemetry.collection_interval_seconds')->value('value');
            $seconds = is_string($stored) ? json_decode($stored, true) : null;

            if (is_int($seconds) && $seconds >= 5 && $seconds <= 30) {
                return $seconds;
            }
        } catch (Throwable) {
            // Keep the last safe environment fallback if settings storage is unavailable.
        }

        return $fallback;
    }

    private function modelSampleIntervalSeconds(): int
    {
        return max(5, min(300, (int) config('telemetry.model_sample_interval_seconds', 5)));
    }

    private function directorySizeIntervalSeconds(): int
    {
        $configured = config('telemetry.directory_size_interval_seconds');

        return max(3600, min(86400, (int) ($configured ?? 43200)));
    }

    /** Persist a bounded replay batch atomically; unique keys make replay idempotent. */
    private function persistBatch(array $records, string $serverId): void
    {
        usort($records, static fn (array $a, array $b): int => (int) ($a['type'] !== 'system') <=> (int) ($b['type'] !== 'system'));
        $modelRecords = array_values(array_filter(
            $records,
            static fn (array $record): bool => ($record['type'] ?? null) === 'models'
                && ($record['server_id'] ?? null) === $serverId,
        ));
        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');

        DB::transaction(function () use ($records, $serverId, $now, $modelRecords): void {
            $servers = [];
            foreach ($records as $record) {
                if (($record['type'] ?? null) !== 'system') {
                    continue;
                }
                $data = $record['data'] ?? [];
                $servers[$serverId] = [
                    'id' => $serverId,
                    'hostname' => substr((string) ($data['hostname'] ?? 'unknown-host'), 0, 128),
                    'os' => isset($data['os']) ? substr((string) $data['os'], 0, 160) : null,
                    'kernel' => isset($data['kernel']) ? substr((string) $data['kernel'], 0, 160) : null,
                    'first_seen_at' => $record['sampled_at'],
                    'last_seen_at' => $record['sampled_at'],
                    'created_at' => $record['sampled_at'],
                    'updated_at' => $now,
                ];
            }
            if ($servers !== []) {
                DB::table('telemetry_servers')->upsert(
                    array_values($servers), ['id'], ['hostname', 'os', 'kernel', 'last_seen_at', 'updated_at'],
                );
            }

            foreach ($records as $record) {
                $type = $record['type'] ?? '';
                if ($type === 'system') {
                    $this->persistSystem($record, $now);
                } elseif ($type === 'gpus') {
                    $this->persistGpus($record, $now);
                } elseif ($type === 'services') {
                    $this->persistServices($record, $now);
                } elseif ($type === 'containers') {
                    $this->persistContainerCgroups($record, $now);
                } elseif ($type === 'journal') {
                    $this->persistJournalEvents($record, $now);
                } elseif ($type === 'kernel_events') {
                    $this->persistKernelEvents($record, $now);
                } elseif ($type === 'llm_request_events') {
                    $this->persistLlmRequestEvents($record, $now);
                } elseif ($type === 'gpu_processes') {
                    $this->persistGpuProcesses($record, $now, $modelRecords);
                } elseif ($type === 'models') {
                    $this->persistModels($record, $now);
                } elseif ($type === 'directory_sizes') {
                    $this->persistDirectorySizes($record, $now);
                }
            }

        }, attempts: 1);
    }

    /** Keep only fixed path scopes and bounded, nullable measured sizes in the spool. */
    private function safeDirectorySizePayload(array $payload): array
    {
        $allowedScopes = ['model_store', 'system_journal'];
        $entries = [];
        $seen = [];
        foreach (array_slice($payload['entries'], 0, count($allowedScopes)) as $entry) {
            if (! is_array($entry) || ! in_array($entry['scope'] ?? null, $allowedScopes, true) || isset($seen[$entry['scope']])) {
                continue;
            }
            $seen[$entry['scope']] = true;
            $available = ($entry['available'] ?? false) === true;
            $size = $available ? $entry['size_bytes'] ?? null : null;
            $reason = $entry['reason_code'] ?? null;
            $entries[] = [
                'scope' => $entry['scope'],
                'size_bytes' => is_int($size) && $size >= 0 && $size <= 1_125_899_906_842_624 ? $size : null,
                'available' => $available && is_int($size) && $size >= 0 && $size <= 1_125_899_906_842_624,
                'reason_code' => in_array($reason, ['source_unavailable', 'scan_timeout', 'measurement_unavailable'], true) ? $reason : null,
            ];
        }

        return ['entries' => $entries];
    }

    private function persistDirectorySizes(array $record, string $now): void
    {
        $allowedScopes = ['model_store', 'system_journal'];
        $rows = [];
        $seen = [];
        foreach (($record['data']['entries'] ?? []) as $entry) {
            if (! is_array($entry) || ! in_array($entry['scope'] ?? null, $allowedScopes, true) || isset($seen[$entry['scope']])) {
                continue;
            }
            $seen[$entry['scope']] = true;
            $size = $this->integer($entry['size_bytes'] ?? null);
            $available = ($entry['available'] ?? false) === true && $size !== null && $size >= 0;
            $rows[] = [
                'server_id' => $record['server_id'], 'scope' => $entry['scope'],
                'sampled_at' => $record['sampled_at'], 'size_bytes' => $available ? $size : null,
                'availability' => $available ? 'available' : 'unavailable',
                'reason_code' => $available ? null : (in_array($entry['reason_code'] ?? null, ['source_unavailable', 'scan_timeout', 'measurement_unavailable'], true) ? $entry['reason_code'] : 'measurement_unavailable'),
                'created_at' => $now, 'updated_at' => $now,
            ];
        }
        $this->insertChunked('directory_size_samples', $rows);
    }

    private function persistSystem(array $record, string $now): void
    {
        $data = $record['data'];
        $memory = $data['memory'] ?? [];
        $disk = $data['disk'] ?? [];
        $root = $disk['root'] ?? [];
        $ai = $disk['ai'] ?? [];
        $cpu = $data['cpu'] ?? [];
        $vm = $data['vm_counters'] ?? [];
        $load = $data['load'] ?? [];
        DB::table('system_samples')->insertOrIgnore([[
            'server_id' => $record['server_id'], 'sampled_at' => $record['sampled_at'],
            'cpu_usage_percent' => $this->numeric($cpu['usage'] ?? null),
            'cpu_temperature_c' => $this->numeric($data['temperature'] ?? null),
            'cpu_user_percent' => $this->numeric($cpu['user_percent'] ?? null),
            'cpu_system_percent' => $this->numeric($cpu['system_percent'] ?? null),
            'cpu_idle_percent' => $this->numeric($cpu['idle_percent'] ?? null),
            'cpu_iowait_percent' => $this->numeric($cpu['iowait_percent'] ?? null),
            'cpu_steal_percent' => $this->numeric($cpu['steal_percent'] ?? null),
            'uptime_seconds' => $this->integer($data['uptime'] ?? null),
            'memory_total_bytes' => $this->integer($memory['total'] ?? null),
            'memory_used_bytes' => $this->integer($memory['used'] ?? null),
            'memory_available_bytes' => $this->integer($memory['available'] ?? null),
            'memory_free_bytes' => $this->integer($memory['free'] ?? null),
            'swap_total_bytes' => $this->integer($memory['swap_total'] ?? null),
            'swap_used_bytes' => $this->integer($memory['swap_used'] ?? null),
            'load_1' => $this->numeric($load['1_minute'] ?? null),
            'load_5' => $this->numeric($load['5_minutes'] ?? null),
            'load_15' => $this->numeric($load['15_minutes'] ?? null),
            'root_disk_total_bytes' => $this->integer($root['total'] ?? null),
            'root_disk_used_bytes' => $this->integer($root['used'] ?? null),
            'root_disk_free_bytes' => $this->integer($root['free'] ?? null),
            'ai_disk_total_bytes' => $this->integer($ai['total'] ?? null),
            'ai_disk_used_bytes' => $this->integer($ai['used'] ?? null),
            'ai_disk_free_bytes' => $this->integer($ai['free'] ?? null),
            'process_count' => $this->integer($data['process_count'] ?? null),
            'thread_count' => $this->integer($data['thread_count'] ?? null),
            'swap_in_bytes_total' => $this->integer($vm['swap_in_bytes_total'] ?? null),
            'swap_out_bytes_total' => $this->integer($vm['swap_out_bytes_total'] ?? null),
            'oom_kill_total' => $this->integer($vm['oom_kill_total'] ?? null),
            'created_at' => $now, 'updated_at' => $now,
        ]]);

        $filesystems = [];
        foreach (($data['filesystems'] ?? []) as $filesystem) {
            $mountPoint = trim((string) ($filesystem['mount_point'] ?? ''));
            if ($mountPoint === '' || ! str_starts_with($mountPoint, '/')) {
                continue;
            }
            $filesystems[] = [
                'server_id' => $record['server_id'],
                'mount_point' => substr($mountPoint, 0, 255),
                'device_name' => isset($filesystem['device_name']) ? substr((string) $filesystem['device_name'], 0, 255) : null,
                'filesystem_type' => isset($filesystem['filesystem_type']) ? substr((string) $filesystem['filesystem_type'], 0, 32) : null,
                'sampled_at' => $record['sampled_at'],
                'total_bytes' => $this->integer($filesystem['total_bytes'] ?? null),
                'used_bytes' => $this->integer($filesystem['used_bytes'] ?? null),
                'available_bytes' => $this->integer($filesystem['available_bytes'] ?? null),
                'reserved_bytes' => $this->integer($filesystem['reserved_bytes'] ?? null),
                'usage_percent' => $this->numeric($filesystem['usage_percent'] ?? null),
                'inodes_total' => $this->integer($filesystem['inodes_total'] ?? null),
                'inodes_used' => $this->integer($filesystem['inodes_used'] ?? null),
                'inodes_available' => $this->integer($filesystem['inodes_available'] ?? null),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        $this->insertChunked('filesystem_samples', $filesystems);

        $coreSamples = [];
        foreach (($cpu['per_core'] ?? []) as $core) {
            if (! is_array($core) || ! is_numeric($core['core'] ?? null)) {
                continue;
            }
            $coreSamples[] = [
                'server_id' => $record['server_id'],
                'core_index' => max(0, min(65535, (int) $core['core'])),
                'sampled_at' => $record['sampled_at'],
                'usage_percent' => $this->numeric($core['usage'] ?? null),
                'frequency_mhz' => $this->numeric($core['frequency_mhz'] ?? null),
                'temperature_c' => $this->numeric($core['temperature_c'] ?? null),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        $this->insertChunked('cpu_core_samples', $coreSamples);

        $network = [];
        foreach (($data['network_interfaces'] ?? []) as $interface) {
            if (empty($interface['name'])) {
                continue;
            }
            $network[] = [
                'server_id' => $record['server_id'], 'interface_name' => substr((string) $interface['name'], 0, 64),
                'sampled_at' => $record['sampled_at'],
                'rx_bytes_total' => $this->integer($interface['rx_bytes_total'] ?? null),
                'tx_bytes_total' => $this->integer($interface['tx_bytes_total'] ?? null),
                'rx_packets_total' => $this->integer($interface['rx_packets_total'] ?? null),
                'tx_packets_total' => $this->integer($interface['tx_packets_total'] ?? null),
                'rx_errors_total' => $this->integer($interface['rx_errors_total'] ?? null),
                'tx_errors_total' => $this->integer($interface['tx_errors_total'] ?? null),
                'rx_dropped_total' => $this->integer($interface['rx_dropped_total'] ?? null),
                'tx_dropped_total' => $this->integer($interface['tx_dropped_total'] ?? null),
                'created_at' => $now, 'updated_at' => $now,
            ];
        }
        $this->insertChunked('network_samples', $network);

        $disks = [];
        foreach (($data['block_devices'] ?? []) as $device) {
            if (empty($device['name'])) {
                continue;
            }
            $disks[] = [
                'server_id' => $record['server_id'], 'device_name' => substr((string) $device['name'], 0, 64),
                'sampled_at' => $record['sampled_at'],
                'read_bytes_total' => $this->integer($device['read_bytes_total'] ?? null),
                'written_bytes_total' => $this->integer($device['written_bytes_total'] ?? null),
                'read_operations_total' => $this->integer($device['read_operations_total'] ?? null),
                'read_time_ms_total' => $this->integer($device['read_time_ms_total'] ?? null),
                'write_operations_total' => $this->integer($device['write_operations_total'] ?? null),
                'write_time_ms_total' => $this->integer($device['write_time_ms_total'] ?? null),
                'io_time_ms_total' => $this->integer($device['io_time_ms_total'] ?? null),
                'created_at' => $now, 'updated_at' => $now,
            ];
        }
        $this->insertChunked('disk_samples', $disks);
    }

    private function persistGpus(array $record, string $now): void
    {
        $inventory = [];
        $samples = [];
        foreach ($record['data'] as $gpu) {
            $uuid = trim((string) ($gpu['uuid'] ?? ''));
            if ($uuid === '') {
                continue;
            }
            $inventory[] = [
                'server_id' => $record['server_id'], 'gpu_uuid' => substr($uuid, 0, 128),
                'gpu_index' => $this->integer($gpu['index'] ?? null),
                'name' => substr((string) ($gpu['name'] ?? 'Unknown GPU'), 0, 160),
                'pci_bus_id' => isset($gpu['pci_bus_id']) ? substr((string) $gpu['pci_bus_id'], 0, 32) : null,
                'driver_version' => isset($gpu['driver_version']) ? substr((string) $gpu['driver_version'], 0, 64) : null,
                'compute_capability' => isset($gpu['compute_capability']) ? substr((string) $gpu['compute_capability'], 0, 24) : null,
                'vbios_version' => isset($gpu['vbios_version']) ? substr((string) $gpu['vbios_version'], 0, 64) : null,
                'memory_total_bytes' => $this->mibToBytes($gpu['memory_total'] ?? null),
                'first_seen_at' => $record['sampled_at'], 'last_seen_at' => $record['sampled_at'],
                'created_at' => $now, 'updated_at' => $now,
            ];
            $samples[] = [
                'server_id' => $record['server_id'], 'gpu_uuid' => substr($uuid, 0, 128),
                'sampled_at' => $record['sampled_at'],
                'temperature_c' => $this->numeric($gpu['temperature'] ?? null),
                'memory_temperature_c' => $this->numeric($gpu['memory_temperature'] ?? null),
                'gpu_utilization_percent' => $this->numeric($gpu['gpu_utilization'] ?? null),
                'memory_utilization_percent' => $this->numeric($gpu['memory_utilization'] ?? null),
                'memory_total_bytes' => $this->mibToBytes($gpu['memory_total'] ?? null),
                'memory_used_bytes' => $this->mibToBytes($gpu['memory_used'] ?? null),
                'memory_free_bytes' => $this->mibToBytes($gpu['memory_free'] ?? null),
                'power_usage_watts' => $this->numeric($gpu['power_usage'] ?? null),
                'power_limit_watts' => $this->numeric($gpu['power_limit'] ?? null),
                'fan_speed_percent' => $this->integer($gpu['fan_speed'] ?? null),
                'graphics_clock_mhz' => $this->integer($gpu['graphics_clock_mhz'] ?? null),
                'memory_clock_mhz' => $this->integer($gpu['memory_clock_mhz'] ?? null),
                'pstate' => $this->nullableText($gpu['pstate'] ?? null, 8),
                'pcie_generation_current' => $this->integer($gpu['pcie_generation_current'] ?? null),
                'pcie_generation_max' => $this->integer($gpu['pcie_generation_max'] ?? null),
                'pcie_width_current' => $this->integer($gpu['pcie_width_current'] ?? null),
                'pcie_width_max' => $this->integer($gpu['pcie_width_max'] ?? null),
                'pcie_rx_bytes_total' => null,
                'pcie_tx_bytes_total' => null,
                'throttle_reasons' => $this->nullableText($gpu['throttle_reasons'] ?? null, 255),
                'created_at' => $now, 'updated_at' => $now,
            ];
        }
        if ($inventory !== []) {
            DB::table('gpu_inventory')->upsert(
                $inventory,
                ['server_id', 'gpu_uuid'],
                ['gpu_index', 'name', 'pci_bus_id', 'driver_version', 'compute_capability', 'vbios_version', 'memory_total_bytes', 'last_seen_at', 'updated_at'],
            );
            $this->insertChunked('gpu_samples', $samples);
        }
    }

    private function persistServices(array $record, string $now): void
    {
        $rows = [];
        foreach ($record['data'] as $service) {
            if (empty($service['unit'])) {
                continue;
            }
            $rows[] = [
                'server_id' => $record['server_id'], 'unit' => substr((string) $service['unit'], 0, 160),
                'sampled_at' => $record['sampled_at'],
                'load_state' => $this->nullableText($service['load_state'] ?? null, 24),
                'active_state' => $this->nullableText($service['status'] ?? null, 24),
                'sub_state' => $this->nullableText($service['substate'] ?? null, 32),
                'unit_file_state' => $this->nullableText($service['unit_file_state'] ?? null, 32),
                'restart_count' => $this->integer($service['restart_count'] ?? null),
                'main_pid' => $this->integer($service['main_pid'] ?? null),
                'memory_current_bytes' => $this->integer($service['memory_current_bytes'] ?? null),
                'cpu_usage_nsec' => $this->integer($service['cpu_usage_nsec'] ?? null),
                'active_since' => $this->timestamp($service['active_since'] ?? null),
                'created_at' => $now, 'updated_at' => $now,
            ];
        }
        $this->insertChunked('service_samples', $rows);
    }

    private function persistContainerCgroups(array $record, string $now): void
    {
        $rows = [];
        $completeSnapshot = true;
        foreach ($record['data'] as $container) {
            if (! is_array($container)) {
                $completeSnapshot = false;

                continue;
            }
            $containerId = $container['container_id'] ?? null;
            if (! is_string($containerId) || ! preg_match('/\A[a-f0-9]{64}\z/', $containerId)) {
                $completeSnapshot = false;

                continue;
            }
            $rows[] = [
                'server_id' => $record['server_id'], 'container_id' => $containerId,
                'sampled_at' => $record['sampled_at'],
                'scope_populated' => is_bool($container['scope_populated'] ?? null) ? (int) $container['scope_populated'] : null,
                'docker_metadata_available' => ($container['docker_metadata_available'] ?? false) === true,
                'docker_name' => $this->nullableText($container['docker_name'] ?? null, 160),
                'docker_image' => $this->nullableText($container['docker_image'] ?? null, 256),
                'docker_state' => in_array($container['docker_state'] ?? null, ['created', 'restarting', 'running', 'removing', 'paused', 'exited', 'dead', 'unknown'], true)
                    ? $container['docker_state'] : null,
                'docker_health' => in_array($container['docker_health'] ?? null, ['starting', 'healthy', 'unhealthy', 'not_configured', 'unknown'], true)
                    ? $container['docker_health'] : null,
                'docker_restart_count' => $this->integer($container['docker_restart_count'] ?? null),
                'docker_started_at' => $this->timestamp($container['docker_started_at'] ?? null),
                'memory_current_bytes' => $this->integer($container['memory_current_bytes'] ?? null),
                'memory_limit_bytes' => $this->integer($container['memory_limit_bytes'] ?? null),
                'cpu_usage_usec' => $this->integer($container['cpu_usage_usec'] ?? null),
                'cpu_user_usec' => $this->integer($container['cpu_user_usec'] ?? null),
                'cpu_system_usec' => $this->integer($container['cpu_system_usec'] ?? null),
                'cpu_nr_periods' => $this->integer($container['cpu_nr_periods'] ?? null),
                'cpu_nr_throttled' => $this->integer($container['cpu_nr_throttled'] ?? null),
                'cpu_throttled_usec' => $this->integer($container['cpu_throttled_usec'] ?? null),
                'pids_current' => $this->integer($container['pids_current'] ?? null),
                'pids_limit' => $this->integer($container['pids_limit'] ?? null),
                'io_read_bytes_total' => $this->integer($container['io_read_bytes_total'] ?? null),
                'io_written_bytes_total' => $this->integer($container['io_written_bytes_total'] ?? null),
                'io_read_operations_total' => $this->integer($container['io_read_operations_total'] ?? null),
                'io_write_operations_total' => $this->integer($container['io_write_operations_total'] ?? null),
                'network_rx_bytes_total' => $this->integer($container['network_rx_bytes_total'] ?? null),
                'network_tx_bytes_total' => $this->integer($container['network_tx_bytes_total'] ?? null),
                'network_rx_packets_total' => $this->integer($container['network_rx_packets_total'] ?? null),
                'network_tx_packets_total' => $this->integer($container['network_tx_packets_total'] ?? null),
                'network_rx_errors_total' => $this->integer($container['network_rx_errors_total'] ?? null),
                'network_tx_errors_total' => $this->integer($container['network_tx_errors_total'] ?? null),
                'network_rx_dropped_total' => $this->integer($container['network_rx_dropped_total'] ?? null),
                'network_tx_dropped_total' => $this->integer($container['network_tx_dropped_total'] ?? null),
                'created_at' => $now, 'updated_at' => $now,
            ];
        }

        $previousSnapshot = null;
        $previousRows = collect();
        $gapSeconds = null;
        if ($completeSnapshot) {
            $previousSnapshot = DB::table('container_scope_snapshots')
                ->where('server_id', $record['server_id'])
                ->where('sampled_at', '<', $record['sampled_at'])
                ->orderByDesc('sampled_at')->first(['sampled_at']);
            if ($previousSnapshot !== null) {
                $previousAt = CarbonImmutable::parse($previousSnapshot->sampled_at, 'UTC');
                $currentAt = CarbonImmutable::parse($record['sampled_at'], 'UTC');
                $gapSeconds = (int) $previousAt->diffInSeconds($currentAt, false);
                if ($gapSeconds > 0 && $gapSeconds <= 45) {
                    $previousRows = DB::table('container_samples')
                        ->where('server_id', $record['server_id'])
                        ->where('sampled_at', $previousSnapshot->sampled_at)->whereNotNull('scope_populated')
                        ->get(['container_id', 'scope_populated'])->keyBy('container_id');
                }
            }
            DB::table('container_scope_snapshots')->insertOrIgnore([[
                'server_id' => $record['server_id'], 'sampled_at' => $record['sampled_at'],
                'scope_count' => min(count(array_filter($rows, static fn (array $row): bool => $row['scope_populated'] !== null)), 65535),
                'created_at' => $now, 'updated_at' => $now,
            ]]);
        }
        $this->insertChunked('container_samples', $rows);

        if (! $completeSnapshot || $previousSnapshot === null || $gapSeconds === null || $gapSeconds < 1 || $gapSeconds > 45) {
            return;
        }

        $currentRows = collect(array_filter($rows, static fn (array $row): bool => $row['scope_populated'] !== null))->keyBy('container_id');
        $events = [];
        $appendEvent = function (
            string $containerId,
            string $eventType,
            ?bool $previousPopulated,
            ?bool $currentPopulated,
        ) use (&$events, $record, $now, $previousSnapshot, $gapSeconds): void {
            $eventKey = hash('sha256', implode('|', [
                $record['server_id'], $containerId, $eventType, $record['sampled_at'],
            ]));
            $events[] = [
                'server_id' => $record['server_id'], 'event_key' => $eventKey,
                'container_id' => $containerId, 'event_type' => $eventType,
                'previous_sampled_at' => $previousSnapshot->sampled_at,
                'observed_at' => $record['sampled_at'], 'sample_gap_seconds' => $gapSeconds,
                'previous_scope_populated' => $previousPopulated === null ? null : (int) $previousPopulated,
                'scope_populated' => $currentPopulated === null ? null : (int) $currentPopulated,
                'created_at' => $now, 'updated_at' => $now,
            ];
        };

        foreach ($currentRows as $containerId => $current) {
            $previous = $previousRows->get($containerId);
            $currentPopulated = is_numeric($current['scope_populated']) ? (bool) $current['scope_populated'] : null;
            if ($previous === null) {
                $appendEvent($containerId, 'appeared_in_cgroup', null, $currentPopulated);

                continue;
            }
            $previousPopulated = is_numeric($previous->scope_populated) ? (bool) $previous->scope_populated : null;
            if ($previousPopulated !== null && $currentPopulated !== null && $previousPopulated !== $currentPopulated) {
                $appendEvent($containerId, 'scope_population_changed', $previousPopulated, $currentPopulated);
            }
        }
        foreach ($previousRows as $containerId => $previous) {
            if ($currentRows->has($containerId)) {
                continue;
            }
            $previousPopulated = is_numeric($previous->scope_populated) ? (bool) $previous->scope_populated : null;
            $appendEvent($containerId, 'no_longer_observed', $previousPopulated, null);
        }
        $this->insertChunked('container_scope_events', $events);
    }

    private function persistJournalEvents(array $record, string $now): void
    {
        $data = $record['data'] ?? [];
        $nextCursor = $data['next_cursor'] ?? null;
        if (! is_string($nextCursor) || strlen($nextCursor) > 512 || ! preg_match('/\A[A-Za-z0-9;=:_-]+\z/', $nextCursor)) {
            return;
        }

        $allowedUnits = (array) config('telemetry.journal_units', []);
        $rows = [];
        foreach (($data['entries'] ?? []) as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $cursor = $entry['cursor'] ?? null;
            $unit = $entry['unit'] ?? null;
            $priority = filter_var($entry['priority'] ?? null, FILTER_VALIDATE_INT);
            if (! is_string($cursor) || strlen($cursor) > 512 || ! preg_match('/\A[A-Za-z0-9;=:_-]+\z/', $cursor)
                || ! is_string($unit) || ! in_array($unit, $allowedUnits, true)
                || $priority === false || $priority < 0 || $priority > 4) {
                continue;
            }
            $occurredAt = $this->timestamp($entry['observed_at'] ?? null);
            if ($occurredAt === null) {
                continue;
            }
            $severity = $priority <= 2 ? 'critical' : ($priority === 3 ? 'error' : 'warning');
            $eventCode = $entry['event_code'] ?? null;
            if (! in_array($eventCode, ['container.critical', 'container.error', 'container.warning'], true)) {
                $eventCode = 'journal.priority.'.$priority;
            }
            $messageId = $entry['message_id'] ?? null;
            if (! is_string($messageId) || ! preg_match('/\A[0-9a-fA-F]{32}\z/', $messageId)) {
                $messageId = null;
            }
            $errno = $this->integer($entry['errno'] ?? null);
            $rows[] = [
                'server_id' => $record['server_id'], 'event_key' => hash('sha256', $cursor),
                'occurred_at' => $occurredAt, 'observed_at' => $record['sampled_at'],
                'source_unit' => $unit, 'priority' => $priority, 'severity' => $severity,
                'event_code' => $eventCode, 'message_id' => $messageId,
                'errno' => $errno !== null && $errno >= 0 ? $errno : null,
                'journal_cursor' => $cursor, 'created_at' => $now, 'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('journal_events')->insertOrIgnore($chunk);
        }
        DB::table('telemetry_journal_cursors')->upsert([[
            'server_id' => $record['server_id'], 'source' => 'systemd-journal',
            'cursor' => $nextCursor, 'updated_at' => $now,
        ]], ['server_id', 'source'], ['cursor', 'updated_at']);
    }

    private function persistKernelEvents(array $record, string $now): void
    {
        $data = $record['data'] ?? [];
        $nextCursor = $data['next_cursor'] ?? null;
        if (! is_string($nextCursor) || strlen($nextCursor) > 512 || ! preg_match('/\A[A-Za-z0-9;=:_-]+\z/', $nextCursor)) {
            return;
        }

        $rows = [];
        foreach (($data['entries'] ?? []) as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $cursor = $entry['cursor'] ?? null;
            $eventCode = $entry['event_code'] ?? null;
            $severity = $entry['severity'] ?? null;
            $priority = filter_var($entry['priority'] ?? null, FILTER_VALIDATE_INT);
            $pattern = '/\A(?:kernel\.oom_kill|(?:nvidia\.xid\.\d{1,3}|pcie\.aer\.(?:corrected|uncorrected|fatal|non-fatal))@[0-9a-f]{4}:[0-9a-f]{2}:[0-9a-f]{2}(?:\.[0-7])?)\z/';
            if (! is_string($cursor) || strlen($cursor) > 512 || ! preg_match('/\A[A-Za-z0-9;=:_-]+\z/', $cursor)
                || ! is_string($eventCode) || ! preg_match($pattern, $eventCode)
                || ! in_array($severity, ['warning', 'error', 'critical'], true)
                || ! in_array($priority, [2, 3, 4], true)) {
                continue;
            }
            $occurredAt = $this->timestamp($entry['observed_at'] ?? null);
            if ($occurredAt === null) {
                continue;
            }
            $rows[] = [
                'server_id' => $record['server_id'], 'event_key' => hash('sha256', 'kernel|'.$cursor),
                'occurred_at' => $occurredAt, 'observed_at' => $record['sampled_at'],
                'source_unit' => 'kernel', 'priority' => $priority, 'severity' => $severity,
                'event_code' => $eventCode, 'message_id' => null, 'errno' => null,
                'journal_cursor' => $cursor, 'created_at' => $now, 'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('journal_events')->insertOrIgnore($chunk);
        }
        DB::table('telemetry_journal_cursors')->upsert([[
            'server_id' => $record['server_id'], 'source' => 'kernel-journal',
            'cursor' => $nextCursor, 'updated_at' => $now,
        ]], ['server_id', 'source'], ['cursor', 'updated_at']);
    }

    private function persistLlmRequestEvents(array $record, string $now): void
    {
        $data = $record['data'] ?? [];
        $nextCursor = $data['next_cursor'] ?? null;
        if (! is_string($nextCursor) || strlen($nextCursor) > 512 || ! preg_match('/\A[A-Za-z0-9;=:_-]+\z/', $nextCursor)) {
            return;
        }
        $allowedEndpoints = ['chat_completions', 'responses', 'completions', 'embeddings'];
        $allowedErrors = ['upstream_http_error', 'upstream_timeout', 'upstream_failure', 'request_cancelled', 'cuda_oom'];
        $allowedClientSources = ['unknown', 'opencode', 'codex', 'open_webui'];
        $allowedSlotBases = ['model_profile_parallel_1', 'vision_service_parallel_1'];
        foreach (($data['entries'] ?? []) as $event) {
            if (! is_array($event)) {
                continue;
            }
            $requestId = $event['request_id'] ?? null;
            $endpoint = $event['endpoint'] ?? null;
            $kind = $event['event'] ?? null;
            $source = $event['client_source'] ?? null;
            $sourceBasis = $event['client_source_basis'] ?? 'unknown';
            $modelId = $event['model_id'] ?? null;
            $startedAt = $this->timestamp($event['started_at'] ?? null);
            $observedAt = $this->timestamp($event['observed_at'] ?? null);
            if (! is_string($requestId) || ! Str::isUuid($requestId)
                || ! in_array($endpoint, $allowedEndpoints, true) || ! in_array($kind, ['started', 'finished'], true)
                || ! in_array($source, $allowedClientSources, true)
                || ! in_array($sourceBasis, ['unknown', 'reported_user_agent'], true)
                || (($source === 'unknown') !== ($sourceBasis === 'unknown'))
                || $startedAt === null || $observedAt === null
                || ($modelId !== null && (! is_string($modelId) || ! preg_match('/\A[A-Za-z0-9._:-]{1,191}\z/', $modelId)))) {
                continue;
            }
            $slotId = $event['llama_slot_id'] ?? null;
            $slotBasis = $event['slot_assignment_basis'] ?? null;
            if (($slotId !== null || $slotBasis !== null)
                && (! is_int($slotId) || $slotId !== 0 || ! in_array($slotBasis, $allowedSlotBases, true))) {
                continue;
            }
            $key = ['server_id' => $record['server_id'], 'request_id' => $requestId];
            $queueWait = $this->integer($event['queue_wait_ms'] ?? null);
            if ($queueWait !== null && ($queueWait < 0 || $queueWait > 86_400_000)) {
                continue;
            }
            if ($kind === 'started') {
                DB::table('llm_requests')->insertOrIgnore([
                    ...$key,
                    'model_id' => $modelId,
                    'endpoint' => $endpoint,
                    'client_source' => $source,
                    'client_source_basis' => $sourceBasis,
                    'llama_slot_id' => $slotId,
                    'slot_assignment_basis' => $slotBasis,
                    'status' => 'in_progress',
                    'started_at' => $startedAt,
                    'queue_wait_ms' => $queueWait,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                continue;
            }
            $status = $event['result'] ?? null;
            if (! in_array($status, ['completed', 'error', 'cancelled'], true)) {
                continue;
            }
            $httpStatus = $this->integer($event['http_status'] ?? null);
            $firstOutput = $this->integer($event['backend_first_output_ms'] ?? null);
            $gatewayFirstOutput = $this->integer($event['gateway_first_output_ms'] ?? null);
            $duration = $this->integer($event['duration_ms'] ?? null);
            $tokenCounts = [];
            foreach (['prompt_tokens', 'completion_tokens', 'reasoning_tokens', 'cached_prompt_tokens'] as $field) {
                $value = $event[$field] ?? null;
                if (is_int($value) && $value >= 0 && $value <= 1_000_000_000) {
                    $tokenCounts[$field] = $value;
                }
            }
            if (isset($tokenCounts['prompt_tokens'], $tokenCounts['cached_prompt_tokens'])
                && $tokenCounts['cached_prompt_tokens'] > $tokenCounts['prompt_tokens']) {
                unset($tokenCounts['cached_prompt_tokens']);
            }
            $tokenUsageSource = ($event['token_usage_source'] ?? null) === 'upstream_sse' && $tokenCounts !== []
                ? 'upstream_sse' : null;
            $decodeWindow = $event['decode_window_ms'] ?? null;
            if (! is_int($decodeWindow) || $decodeWindow < 0 || $decodeWindow > 86_400_000
                || ($duration !== null && $decodeWindow > $duration)) {
                $decodeWindow = null;
            }
            $errorCode = $event['error_code'] ?? null;
            if (($httpStatus !== null && ($httpStatus < 100 || $httpStatus > 599))
                || ($firstOutput !== null && ($firstOutput < 0 || $firstOutput > 86_400_000))
                || ($gatewayFirstOutput !== null && ($gatewayFirstOutput < 0 || $gatewayFirstOutput > 86_400_000))
                || ($duration !== null && ($duration < 0 || $duration > 86_400_000))
                || ($errorCode !== null && ! in_array($errorCode, $allowedErrors, true))) {
                continue;
            }
            $updates = [
                'model_id' => $modelId,
                'endpoint' => $endpoint,
                'client_source' => $source,
                'client_source_basis' => $sourceBasis,
                'llama_slot_id' => $slotId,
                'slot_assignment_basis' => $slotBasis,
                'status' => $status,
                'finished_at' => $observedAt,
                'http_status' => $httpStatus,
                'backend_first_output_ms' => $firstOutput,
                'gateway_first_output_ms' => $gatewayFirstOutput,
                'queue_wait_ms' => $queueWait,
                'duration_ms' => $duration,
                'prompt_tokens' => $tokenCounts['prompt_tokens'] ?? null,
                'completion_tokens' => $tokenCounts['completion_tokens'] ?? null,
                'reasoning_tokens' => $tokenCounts['reasoning_tokens'] ?? null,
                'cached_prompt_tokens' => $tokenCounts['cached_prompt_tokens'] ?? null,
                'decode_window_ms' => $decodeWindow,
                'token_usage_source' => $tokenUsageSource,
                'error_code' => $errorCode,
                'updated_at' => $now,
            ];
            $updated = DB::table('llm_requests')->where($key)->update($updates);
            if ($updated === 0 && ! DB::table('llm_requests')->where($key)->exists()) {
                DB::table('llm_requests')->insertOrIgnore([
                    ...$key,
                    ...$updates,
                    'started_at' => $startedAt,
                    'created_at' => $now,
                ]);
            }
        }
        DB::table('telemetry_journal_cursors')->upsert([[
            'server_id' => $record['server_id'], 'source' => 'model-request-journal',
            'cursor' => $nextCursor, 'updated_at' => $now,
        ]], ['server_id', 'source'], ['cursor', 'updated_at']);
    }

    /**
     * Keep request-event payloads safe even when the database is unavailable and
     * records must be written to the persistent spool. Unknown fields can contain
     * prompts, responses, tool output, credentials, or other user content.
     */
    private function safeLlmRequestEventPayload(array $payload): array
    {
        $nextCursor = $payload['next_cursor'] ?? null;
        if (! is_string($nextCursor) || strlen($nextCursor) > 512 || ! preg_match('/\A[A-Za-z0-9;=:_-]+\z/', $nextCursor)) {
            return ['entries' => [], 'next_cursor' => null];
        }

        $safeEntries = [];
        foreach (array_slice($payload['entries'] ?? [], 0, 100) as $event) {
            if (! is_array($event)) {
                continue;
            }
            $requestId = $event['request_id'] ?? null;
            $endpoint = $event['endpoint'] ?? null;
            $kind = $event['event'] ?? null;
            $source = $event['client_source'] ?? 'unknown';
            $sourceBasis = $event['client_source_basis'] ?? 'unknown';
            $modelId = $event['model_id'] ?? null;
            $startedAt = $this->timestamp($event['started_at'] ?? null);
            $observedAt = $this->timestamp($event['observed_at'] ?? null);
            if (! is_string($requestId) || ! Str::isUuid($requestId)
                || ! in_array($endpoint, ['chat_completions', 'responses', 'completions', 'embeddings'], true)
                || ! in_array($kind, ['started', 'finished'], true)
                || ! in_array($source, ['unknown', 'opencode', 'codex', 'open_webui'], true)
                || ! in_array($sourceBasis, ['unknown', 'reported_user_agent'], true)
                || (($source === 'unknown') !== ($sourceBasis === 'unknown'))
                || $startedAt === null || $observedAt === null
                || ($modelId !== null && (! is_string($modelId) || ! preg_match('/\A[A-Za-z0-9._:-]{1,191}\z/', $modelId)))) {
                continue;
            }

            $slotId = $event['llama_slot_id'] ?? null;
            $slotBasis = $event['slot_assignment_basis'] ?? null;
            if (($slotId !== null || $slotBasis !== null)
                && (! is_int($slotId) || $slotId !== 0
                    || ! in_array($slotBasis, ['model_profile_parallel_1', 'vision_service_parallel_1'], true))) {
                continue;
            }

            $safe = [
                'request_id' => $requestId,
                'endpoint' => $endpoint,
                'event' => $kind,
                'client_source' => $source,
                'client_source_basis' => $sourceBasis,
                'model_id' => $modelId,
                'started_at' => $startedAt,
                'observed_at' => $observedAt,
            ];
            if ($slotId !== null) {
                $safe['llama_slot_id'] = $slotId;
                $safe['slot_assignment_basis'] = $slotBasis;
            }
            $queueWait = $event['queue_wait_ms'] ?? null;
            if (is_int($queueWait) && $queueWait >= 0 && $queueWait <= 86_400_000) {
                $safe['queue_wait_ms'] = $queueWait;
            }

            if ($kind === 'finished') {
                $result = $event['result'] ?? null;
                if (! in_array($result, ['completed', 'error', 'cancelled'], true)) {
                    continue;
                }
                $safe['result'] = $result;
                $status = $event['http_status'] ?? null;
                $safe['http_status'] = is_int($status) && $status >= 100 && $status <= 599 ? $status : null;
                foreach ([
                    'backend_first_output_ms', 'gateway_first_output_ms', 'duration_ms', 'decode_window_ms',
                ] as $field) {
                    $value = $event[$field] ?? null;
                    if (is_int($value) && $value >= 0 && $value <= 86_400_000) {
                        $safe[$field] = $value;
                    }
                }
                $error = $event['error_code'] ?? null;
                $safe['error_code'] = in_array($error, [null, 'upstream_http_error', 'upstream_timeout', 'upstream_failure', 'request_cancelled', 'cuda_oom'], true)
                    ? $error : null;
                foreach (['prompt_tokens', 'completion_tokens', 'reasoning_tokens', 'cached_prompt_tokens'] as $field) {
                    $value = $event[$field] ?? null;
                    if (is_int($value) && $value >= 0 && $value <= 1_000_000_000) {
                        $safe[$field] = $value;
                    }
                }
                if (($event['token_usage_source'] ?? null) === 'upstream_sse'
                    && array_intersect(['prompt_tokens', 'completion_tokens', 'reasoning_tokens', 'cached_prompt_tokens'], array_keys($safe)) !== []) {
                    $safe['token_usage_source'] = 'upstream_sse';
                }
            }
            $safeEntries[] = $safe;
        }

        return ['entries' => $safeEntries, 'next_cursor' => $nextCursor];
    }

    private function persistGpuProcesses(array $record, string $now, array $modelRecords = []): void
    {
        $sampledAt = $record['sampled_at'];
        $processes = $record['data'];
        DB::table('gpu_process_snapshots')->insertOrIgnore([[
            'server_id' => $record['server_id'], 'sampled_at' => $sampledAt,
            'process_count' => count($processes), 'created_at' => $now, 'updated_at' => $now,
        ]]);

        $seenKeys = [];
        foreach ($processes as $process) {
            $gpuUuid = trim((string) ($process['gpu_uuid'] ?? ''));
            $pid = $this->integer($process['pid'] ?? null);
            $bootId = trim((string) ($process['boot_id'] ?? ''));
            if ($gpuUuid === '' || $pid === null || $bootId === '') {
                continue;
            }
            $startTicks = $this->integer($process['process_start_ticks'] ?? null);
            $confident = $startTicks !== null;
            $identity = implode('|', [
                $record['server_id'], $gpuUuid, $bootId, $pid,
                $confident ? $startTicks : $sampledAt,
            ]);
            $processKey = hash('sha256', $identity);
            $seenKeys[] = $processKey;
            $memoryBytes = $this->mibToBytes($process['used_memory_mib'] ?? null);
            DB::table('gpu_process_lifecycles')->upsert([[
                'server_id' => $record['server_id'], 'process_key' => $processKey,
                'gpu_uuid' => substr($gpuUuid, 0, 128), 'pid' => $pid, 'boot_id' => substr($bootId, 0, 64),
                'process_start_ticks' => $startTicks, 'identity_confident' => $confident,
                'process_name' => substr((string) ($process['process_name'] ?? 'unknown'), 0, 160),
                'service_unit' => $this->nullableText($process['service_unit'] ?? null, 160),
                'container_id' => $this->nullableText($process['container_id'] ?? null, 96),
                'model_id' => null, 'workload_type' => $this->gpuWorkloadType($process),
                'process_started_at' => $this->timestamp($process['process_started_at'] ?? null),
                'first_seen_at' => $sampledAt, 'last_seen_at' => $sampledAt,
                'ended_observed_at' => null, 'peak_vram_bytes' => $memoryBytes,
                'created_at' => $now, 'updated_at' => $now,
            ]], ['server_id', 'process_key'], [
                'last_seen_at', 'process_name', 'service_unit', 'container_id', 'workload_type', 'ended_observed_at', 'updated_at',
            ]);

            if ($memoryBytes !== null) {
                DB::table('gpu_process_lifecycles')
                    ->where('server_id', $record['server_id'])
                    ->where('process_key', $processKey)
                    ->update(['peak_vram_bytes' => DB::raw('GREATEST(COALESCE(peak_vram_bytes, 0), '.(int) $memoryBytes.')')]);
            }

            $lifecycleId = DB::table('gpu_process_lifecycles')
                ->where('server_id', $record['server_id'])
                ->where('process_key', $processKey)
                ->value('id');
            if ($lifecycleId !== null) {
                $modelId = $this->modelIdForGpuProcess($process, $sampledAt, $modelRecords);
                DB::table('gpu_process_samples')->insertOrIgnore([[
                    'process_lifecycle_id' => $lifecycleId, 'sampled_at' => $sampledAt,
                    'model_id' => $modelId,
                    'used_vram_bytes' => $memoryBytes,
                    'gpu_utilization_percent' => $this->boundedPercent($process['gpu_utilization_percent'] ?? null),
                    'created_at' => $now, 'updated_at' => $now,
                ]]);
            }
        }

        DB::table('gpu_process_lifecycles')
            ->where('server_id', $record['server_id'])
            ->whereNull('ended_observed_at')
            ->where('last_seen_at', '<', $sampledAt)
            ->update(['ended_observed_at' => $sampledAt, 'updated_at' => $now]);
    }

    /**
     * Link one GPU process sample only to an unambiguous loaded model observed
     * within the same bounded collector batch. Missing or stale evidence stays NULL.
     */
    private function modelIdForGpuProcess(array $process, string $processSampledAt, array $modelRecords): ?string
    {
        if (strtolower(trim((string) ($process['service_unit'] ?? ''))) !== 'ai-llama-server.service'
            || strtolower(trim((string) ($process['process_name'] ?? ''))) !== 'llama-server') {
            return null;
        }

        try {
            $processTime = CarbonImmutable::parse($processSampledAt, 'UTC')->getTimestamp();
        } catch (Throwable) {
            return null;
        }

        $nearest = null;
        $nearestDelta = PHP_INT_MAX;
        $nearestTied = false;
        foreach ($modelRecords as $modelRecord) {
            try {
                $modelTime = CarbonImmutable::parse((string) ($modelRecord['sampled_at'] ?? ''), 'UTC')->getTimestamp();
            } catch (Throwable) {
                continue;
            }
            $delta = abs($modelTime - $processTime);
            if ($delta > 7) {
                continue;
            }
            if ($delta < $nearestDelta) {
                $nearest = $modelRecord;
                $nearestDelta = $delta;
                $nearestTied = false;
            } elseif ($delta === $nearestDelta) {
                $nearestTied = true;
            }
        }

        if (! is_array($nearest) || $nearestTied || ! is_array($nearest['data'] ?? null)) {
            return null;
        }

        $loaded = array_values(array_filter(
            $nearest['data'],
            static fn (mixed $model): bool => is_array($model) && ($model['status'] ?? null) === 'loaded',
        ));
        if (count($loaded) !== 1) {
            return null;
        }

        $modelId = $loaded[0]['model_id'] ?? null;
        if (! is_string($modelId) || strlen($modelId) > 191
            || ! preg_match('/^[A-Za-z0-9._:-]+$/', $modelId)) {
            return null;
        }

        return $modelId;
    }

    private function gpuWorkloadType(array $process): string
    {
        $serviceUnit = strtolower(trim((string) ($process['service_unit'] ?? '')));
        $processName = strtolower(trim((string) ($process['process_name'] ?? '')));

        if ($serviceUnit === 'ai-llama-server.service' || $processName === 'llama-server') {
            return 'llm';
        }

        if ($serviceUnit === 'ai-comfyui.service') {
            return 'image_generation';
        }

        if ($serviceUnit === 'ai-vision-api.service') {
            return 'vision';
        }

        if (in_array($serviceUnit, [
            'ai-control-center-host-agent.service', 'ai-gpu-health-monitor.service',
            'ai-gpu-resource-gate.service', 'docker.service',
        ], true)) {
            return 'system';
        }

        return 'unknown';
    }

    private function persistModels(array $record, string $now): void
    {
        foreach (($record['data'] ?? []) as $model) {
            if (! is_array($model) || empty($model['model_id'])) {
                continue;
            }
            $modelId = substr((string) $model['model_id'], 0, 191);
            $configuration = is_array($model['configuration'] ?? null) ? $model['configuration'] : [];
            $catalogMetadata = $this->safeModelCatalogMetadata($model['catalog_metadata'] ?? null);
            $status = in_array($model['status'] ?? null, ['unloaded', 'queued', 'loading', 'loaded', 'unloading', 'load_error', 'unknown'], true)
                ? $model['status'] : 'unknown';
            $existing = DB::table('model_inventory')->where('server_id', $record['server_id'])
                ->where('model_id', $modelId)->first(['status']);
            DB::table('model_inventory')->upsert([[
                'server_id' => $record['server_id'], 'model_id' => $modelId,
                'display_name' => substr((string) ($model['display_name'] ?? $modelId), 0, 191),
                'status' => $status,
                'source_state' => $this->nullableText($model['source_state'] ?? null, 48),
                'model_path' => $this->nullableText($configuration['model_path'] ?? null, 512),
                'context_configured' => $this->integer($configuration['context_configured'] ?? null),
                'context_length_catalog' => $this->integer($catalogMetadata['context_length_catalog'] ?? null),
                'native_context' => $this->integer($catalogMetadata['native_context'] ?? null),
                'parameter_count' => $this->integer($catalogMetadata['parameter_count'] ?? null),
                'model_size_bytes' => $this->integer($catalogMetadata['model_size_bytes'] ?? null),
                'quantization' => $this->nullableText($catalogMetadata['quantization'] ?? null, 48),
                'max_output_configured' => $this->integer($configuration['max_output_configured'] ?? null),
                'batch_size' => $this->integer($configuration['batch_size'] ?? null),
                'ubatch_size' => $this->integer($configuration['ubatch_size'] ?? null),
                'parallel_slots' => $this->integer($configuration['parallel_slots'] ?? null),
                'configuration' => json_encode($configuration, JSON_THROW_ON_ERROR),
                'catalog_metadata' => json_encode($catalogMetadata, JSON_THROW_ON_ERROR),
                'first_seen_at' => $record['sampled_at'], 'last_seen_at' => $record['sampled_at'],
                'created_at' => $now, 'updated_at' => $now,
            ]], ['server_id', 'model_id'], [
                'display_name', 'status', 'source_state', 'model_path', 'context_configured', 'context_length_catalog',
                'native_context', 'parameter_count', 'model_size_bytes', 'quantization', 'max_output_configured',
                'batch_size', 'ubatch_size', 'parallel_slots', 'configuration', 'catalog_metadata', 'last_seen_at', 'updated_at',
            ]);

            $previous = $existing?->status;
            if ($previous !== $status) {
                $eventAt = (string) $record['sampled_at'];
                $eventKey = hash('sha256', implode('|', [$record['server_id'], $modelId, $previous ?? 'initial', $status, $eventAt]));
                DB::table('model_lifecycle_events')->insertOrIgnore([[
                    'server_id' => $record['server_id'], 'model_id' => $modelId, 'event_key' => $eventKey,
                    'event_type' => $previous === null ? 'discovered' : 'status_changed',
                    'from_status' => $previous, 'to_status' => $status, 'observed_at' => $eventAt,
                    'source' => 'llama-router', 'created_at' => $now, 'updated_at' => $now,
                ]]);
            }

            $sample = is_array($model['sample'] ?? null) ? $model['sample'] : [];
            DB::table('model_runtime_samples')->insertOrIgnore([[
                'server_id' => $record['server_id'], 'model_id' => $modelId, 'sampled_at' => $record['sampled_at'],
                'status' => $status,
                'active_slots' => $this->integer($sample['active_slots'] ?? null),
                'context_per_slot' => $this->integer($sample['context_per_slot'] ?? null),
                'active_prompt_tokens' => $this->integer($sample['active_prompt_tokens'] ?? null),
                'active_prompt_tokens_processed' => $this->integer($sample['active_prompt_tokens_processed'] ?? null),
                'active_prompt_tokens_cached' => $this->integer($sample['active_prompt_tokens_cached'] ?? null),
                'active_decode_tokens' => $this->integer($sample['active_decode_tokens'] ?? null),
                'active_output_budget_tokens' => $this->integer($sample['active_output_budget_tokens'] ?? null),
                'prompt_tokens_total' => $this->integer($sample['prompt_tokens_total'] ?? null),
                'prompt_tokens_cached_total' => $this->integer($sample['prompt_tokens_cached_total'] ?? null),
                'decode_tokens_total' => $this->integer($sample['decode_tokens_total'] ?? null),
                'requests_processing' => $this->integer($sample['requests_processing'] ?? null),
                'requests_deferred' => $this->integer($sample['requests_deferred'] ?? null),
                'prompt_seconds_total' => $this->numeric($sample['prompt_seconds_total'] ?? null),
                'decode_seconds_total' => $this->numeric($sample['decode_seconds_total'] ?? null),
                'created_at' => $now, 'updated_at' => $now,
            ]]);
        }
    }

    /** @return array<string, int|string|array|null> */
    private function safeModelCatalogMetadata(mixed $value): array
    {
        $metadata = is_array($value) ? $value : [];
        $modalities = static function (mixed $items): array {
            if (! is_array($items)) {
                return [];
            }

            return array_values(array_unique(array_filter(
                $items,
                static fn ($item): bool => is_string($item) && in_array($item, ['text', 'image', 'audio', 'video'], true),
            )));
        };
        $hasSource = ($metadata['metadata_source'] ?? null) === 'llama.cpp /v1/models meta';

        return [
            'metadata_source' => $hasSource ? 'llama.cpp /v1/models meta' : null,
            'model_architecture' => is_string($metadata['model_architecture'] ?? null)
                && preg_match('/^[A-Za-z0-9._+-]{1,48}$/', $metadata['model_architecture']) === 1
                    ? $metadata['model_architecture'] : null,
            'input_modalities' => $modalities($metadata['input_modalities'] ?? null),
            'output_modalities' => $modalities($metadata['output_modalities'] ?? null),
            'context_length_catalog' => $this->integer($metadata['context_length_catalog'] ?? null),
            'native_context' => $this->integer($metadata['native_context'] ?? null),
            'parameter_count' => $this->integer($metadata['parameter_count'] ?? null),
            'model_size_bytes' => $this->integer($metadata['model_size_bytes'] ?? null),
            'quantization' => $this->nullableText($metadata['quantization'] ?? null, 48),
        ];
    }

    private function insertChunked(string $table, array $rows): void
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table($table)->insertOrIgnore($chunk);
        }
    }

    private function numeric(mixed $value): int|float|null
    {
        return is_numeric($value) ? (float) $value : null;
    }

    private function boundedPercent(mixed $value): ?float
    {
        $number = $this->numeric($value);

        return $number !== null && $number >= 0 && $number <= 100 ? $number : null;
    }

    private function integer(mixed $value): ?int
    {
        return is_numeric($value) ? max(0, (int) $value) : null;
    }

    private function mibToBytes(mixed $value): ?int
    {
        $mib = $this->integer($value);

        return $mib === null ? null : $mib * self::GPU_MEMORY_MIB;
    }

    private function nullableText(mixed $value, int $maxLength): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' || in_array(strtoupper($value), ['N/A', 'NA', '[N/A]'], true)
            ? null
            : substr($value, 0, $maxLength);
    }

    private function timestamp(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse($value)->utc()->format('Y-m-d H:i:s.u');
        } catch (Throwable) {
            return null;
        }
    }
}
