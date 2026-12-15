<?php

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class SampleDatabaseSizeCommand extends Command
{
    protected $signature = 'telemetry:storage-sample {--once : Record one database metadata sample}';

    protected $description = 'Record a bounded MariaDB schema-size sample without scanning application rows.';

    public function handle(): int
    {
        $connection = DB::connection();
        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->line('Skipped: database-size metadata sampling requires MySQL/MariaDB.');

            return self::SUCCESS;
        }

        try {
            $server = DB::table('telemetry_servers')->orderByDesc('last_seen_at')->first(['id']);
            if ($server === null) {
                $this->line('Skipped: no telemetry server identity is available yet.');

                return self::SUCCESS;
            }
            $schema = $connection->getDatabaseName();
            $tables = $connection->select(
                'SELECT COALESCE(SUM(DATA_LENGTH), 0) AS data_bytes,
                        COALESCE(SUM(INDEX_LENGTH), 0) AS index_bytes,
                        COALESCE(SUM(TABLE_ROWS), 0) AS estimated_row_count,
                        COUNT(*) AS table_count
                   FROM information_schema.TABLES
                  WHERE TABLE_SCHEMA = ?',
                [$schema],
            );
            $metadata = $tables[0] ?? null;
            if ($metadata === null) {
                throw new \RuntimeException('Database metadata query returned no result.');
            }

            $sampleAt = CarbonImmutable::now('UTC')->startOfMinute();
            $sampleAt = $sampleAt->setMinute(intdiv($sampleAt->minute, 15) * 15)->format('Y-m-d H:i:s');
            $diskFree = DB::table('system_samples')->where('server_id', $server->id)
                ->where('sampled_at', '>=', now('UTC')->subSeconds(30))
                ->orderByDesc('sampled_at')->value('ai_disk_free_bytes');
            DB::table('database_size_samples')->upsert([[
                'server_id' => $server->id,
                'sampled_at' => $sampleAt,
                'schema_name' => $schema,
                'table_count' => max(0, (int) $metadata->table_count),
                'estimated_row_count' => max(0, (int) $metadata->estimated_row_count),
                'data_bytes' => max(0, (int) $metadata->data_bytes),
                'index_bytes' => max(0, (int) $metadata->index_bytes),
                'ai_disk_free_bytes' => $diskFree === null ? null : (int) $diskFree,
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]], ['server_id', 'sampled_at'], [
                'schema_name', 'table_count', 'estimated_row_count', 'data_bytes', 'index_bytes',
                'ai_disk_free_bytes', 'updated_at',
            ]);
            $this->line('Database size sample recorded.');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            Log::warning('Database size metadata sample failed.', ['exception' => $exception::class]);
            $this->error('Database size sample unavailable; details were not emitted.');

            return self::FAILURE;
        }
    }
}
