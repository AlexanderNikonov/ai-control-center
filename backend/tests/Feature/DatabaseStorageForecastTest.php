<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DatabaseStorageForecastTest extends TestCase
{
    private string $serverId = 'cfd831f3-13e1-4f4a-a7e9-b916c81dd921';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);

        $now = now('UTC');
        DB::table('telemetry_servers')->insert([
            'id' => $this->serverId, 'hostname' => 'forecast-test', 'first_seen_at' => $now,
            'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $pdo = DB::connection('sqlite')->getPdo();
        config(['database.connections.sqlite-mariadb-metadata' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]]);
        DB::extend('sqlite-mariadb-metadata', static function () use ($pdo): SQLiteConnection {
            return new class($pdo, 'testing', '', []) extends SQLiteConnection
            {
                public function getDriverName()
                {
                    return 'mysql';
                }

                public function selectOne($query, $bindings = [], $useReadPdo = true)
                {
                    if (str_contains($query, 'information_schema.TABLES')) {
                        return (object) ['data_bytes' => 100, 'index_bytes' => 20, 'estimated_rows' => 5, 'table_count' => 1];
                    }

                    return parent::selectOne($query, $bindings, $useReadPdo);
                }

                public function select($query, $bindings = [], $useReadPdo = true)
                {
                    if (str_contains($query, 'information_schema.TABLES')) {
                        return [(object) ['table_name' => 'telemetry_samples', 'estimated_rows' => 5, 'data_bytes' => 100, 'index_bytes' => 20]];
                    }

                    return parent::select($query, $bindings, $useReadPdo);
                }
            };
        });
        config(['database.default' => 'sqlite-mariadb-metadata']);
        DB::purge('sqlite-mariadb-metadata');
    }

    public function test_admin_forecast_uses_filesystem_consumption_not_database_growth(): void
    {
        $now = now('UTC')->startOfSecond();
        $this->insertDatabaseSample($now->copy()->subDay(), 10 * 1024 ** 3);
        $this->insertDatabaseSample($now, 16 * 1024 ** 3);
        $this->insertSystemSample($now->copy()->subDay(), 48 * 1024 ** 3);
        $this->insertSystemSample($now, 46 * 1024 ** 3);

        $response = $this->actingAs($this->makeAdmin(), 'sanctum')->getJson('/api/admin/storage')->assertOk();

        $response->assertJsonPath('availability', 'available')
            ->assertJsonPath('data.growth_bytes_per_day', 6 * 1024 ** 3)
            ->assertJsonPath('data.disk_consumption_bytes_per_day', 2 * 1024 ** 3)
            ->assertJsonPath('data.disk_free_bytes', 46 * 1024 ** 3)
            ->assertJsonPath('data.days_until_reserve', 8)
            ->assertJsonPath('data.disk_forecast_from', $now->copy()->subDay()->toIso8601String())
            ->assertJsonPath('data.disk_forecast_to', $now->toIso8601String());
    }

    public function test_admin_forecast_is_null_when_latest_disk_snapshot_is_stale(): void
    {
        $now = now('UTC')->startOfSecond();
        $this->insertDatabaseSample($now, 10 * 1024 ** 3);
        $this->insertSystemSample($now->copy()->subDay(), 48 * 1024 ** 3);
        $this->insertSystemSample($now->copy()->subSeconds(31), 46 * 1024 ** 3);

        $response = $this->actingAs($this->makeAdmin(), 'sanctum')->getJson('/api/admin/storage')->assertOk();

        $response->assertJsonPath('data.disk_free_bytes', null)
            ->assertJsonPath('data.disk_consumption_bytes_per_day', null)
            ->assertJsonPath('data.days_until_reserve', null)
            ->assertJsonPath('data.disk_forecast_from', null)
            ->assertJsonPath('data.disk_forecast_to', null);
    }

    private function insertDatabaseSample($sampledAt, int $size): void
    {
        DB::table('database_size_samples')->insert([
            'server_id' => $this->serverId, 'sampled_at' => $sampledAt, 'schema_name' => 'testing',
            'table_count' => 1, 'estimated_row_count' => 5, 'data_bytes' => $size, 'index_bytes' => 0,
            'created_at' => $sampledAt, 'updated_at' => $sampledAt,
        ]);
    }

    private function insertSystemSample($sampledAt, int $diskFree): void
    {
        DB::table('system_samples')->insert([
            'server_id' => $this->serverId, 'sampled_at' => $sampledAt, 'ai_disk_free_bytes' => $diskFree,
            'created_at' => $sampledAt, 'updated_at' => $sampledAt,
        ]);
    }

    private function makeAdmin(): User
    {
        $now = now('UTC');
        $id = DB::table('users')->insertGetId([
            'name' => 'Storage admin', 'email' => 'storage-admin@example.test', 'password' => Hash::make('test-password'),
            'role' => 'admin', 'created_at' => $now, 'updated_at' => $now,
        ]);

        return User::query()->findOrFail($id);
    }
}
