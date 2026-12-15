<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DatabaseStorageControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public function test_storage_metadata_is_admin_only_and_sqlite_is_reported_as_unsupported(): void
    {
        $user = $this->makeUser('user');
        $this->actingAs($user, 'sanctum')->getJson('/api/admin/storage')->assertForbidden();

        $admin = $this->makeUser('admin');
        $response = $this->actingAs($admin, 'sanctum')->getJson('/api/admin/storage')->assertOk();
        $response->assertJsonPath('availability', 'unsupported_driver');
        $response->assertJsonPath('data.retention.raw_days', 7);
        $response->assertJsonPath('data.retention.request_days', 365);
        self::assertSame([], $response->json('data.tables'));
    }

    public function test_retention_settings_are_admin_only_and_preserve_each_rollup_tier(): void
    {
        $policy = [
            'raw_days' => 14,
            'model_sample_days' => 14,
            'process_days' => 730,
            'model_event_days' => 730,
            'journal_days' => 365,
            'request_days' => 365,
            'incident_days' => 365,
            'storage_sample_days' => 400,
            'rollup_days' => ['86400' => 3000, '900' => 500, '60' => 120, '3600' => 1200],
        ];
        $user = $this->makeUser('user');
        $this->actingAs($user, 'sanctum')->putJson('/api/admin/storage/retention', $policy)->assertForbidden();

        $admin = $this->makeUser('admin');
        $this->actingAs($admin, 'sanctum')->putJson('/api/admin/storage/retention', $policy)->assertOk();
        $stored = json_decode((string) DB::table('settings')->where('key', 'telemetry_retention_policy')->value('value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(120, $stored['rollup_days']['60']);
        self::assertSame(500, $stored['rollup_days']['900']);
        self::assertSame(1200, $stored['rollup_days']['3600']);
        self::assertSame(3000, $stored['rollup_days']['86400']);

        $legacyPolicy = $policy;
        unset($legacyPolicy['request_days']);
        $this->actingAs($admin, 'sanctum')->putJson('/api/admin/storage/retention', $legacyPolicy)->assertOk();
        self::assertSame(365, json_decode((string) DB::table('settings')->where('key', 'telemetry_retention_policy')->value('value'), true, flags: JSON_THROW_ON_ERROR)['request_days']);

        $this->actingAs($admin, 'sanctum')->putJson('/api/admin/storage/retention', [...$policy, 'raw_days' => 6])->assertUnprocessable();
        $this->actingAs($admin, 'sanctum')->putJson('/api/admin/storage/retention', [...$policy, 'request_days' => 89])->assertUnprocessable();
        $this->actingAs($admin, 'sanctum')->putJson('/api/admin/storage/retention', [...$policy, 'storage_sample_days' => 364])->assertUnprocessable();
    }

    public function test_database_size_sampler_skips_sqlite_without_fabricating_a_sample(): void
    {
        self::assertSame(0, Artisan::call('telemetry:storage-sample', ['--once' => true]));
        self::assertSame(0, DB::table('database_size_samples')->count());
        self::assertStringContainsString('requires MySQL/MariaDB', Artisan::output());
    }

    public function test_generic_settings_api_cannot_read_or_write_retention_policy(): void
    {
        $now = now('UTC');
        DB::table('settings')->insert([
            'key' => 'telemetry_retention_policy',
            'value' => json_encode(['raw_days' => 7], JSON_THROW_ON_ERROR),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $user = $this->makeUser('user');

        $this->actingAs($user, 'sanctum')->getJson('/api/settings')
            ->assertOk()->assertJsonMissingPath('data.telemetry_retention_policy');
        $this->actingAs($user, 'sanctum')->postJson('/api/settings', [
            'key' => 'telemetry_retention_policy', 'value' => '{"raw_days":1}',
        ])->assertUnprocessable();
        $this->actingAs($user, 'sanctum')->postJson('/api/settings', [
            'key' => 'panel.refresh_seconds', 'value' => '10',
        ])->assertForbidden();
        $admin = $this->makeUser('admin');
        $this->actingAs($admin, 'sanctum')->postJson('/api/settings', [
            'key' => 'panel.refresh_seconds', 'value' => '10',
        ])->assertOk();
        $this->actingAs($admin, 'sanctum')->postJson('/api/settings', [
            'key' => 'panel.refresh_seconds', 'value' => '60',
        ])->assertUnprocessable();

        self::assertSame('{"raw_days":7}', DB::table('settings')->where('key', 'telemetry_retention_policy')->value('value'));
    }

    public function test_generic_global_setting_write_is_rate_limited(): void
    {
        $user = $this->makeUser('admin');
        $payload = ['key' => 'panel.refresh_seconds', 'value' => '10'];

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->actingAs($user, 'sanctum')->postJson('/api/settings', $payload)->assertOk();
        }

        $this->actingAs($user, 'sanctum')->postJson('/api/settings', $payload)->assertTooManyRequests();
    }

    public function test_request_export_limit_does_not_consume_admin_retention_limit(): void
    {
        $admin = $this->makeUser('admin');
        $this->actingAs($admin, 'sanctum');

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->getJson('/api/llm/requests/export?format=invalid')->assertUnprocessable();
        }

        $policy = [
            'raw_days' => 14,
            'model_sample_days' => 14,
            'process_days' => 730,
            'model_event_days' => 730,
            'journal_days' => 365,
            'request_days' => 365,
            'incident_days' => 365,
            'storage_sample_days' => 400,
            'rollup_days' => ['60' => 120, '900' => 500, '3600' => 1200, '86400' => 3000],
        ];

        $this->putJson('/api/admin/storage/retention', $policy)->assertOk();
        $this->getJson('/api/telemetry/journal/events/export?format=invalid')->assertUnprocessable();
        $this->getJson('/api/llm/requests/export?format=invalid')->assertTooManyRequests();
    }

    private function makeUser(string $role): User
    {
        $now = now('UTC');
        $id = DB::table('users')->insertGetId([
            'name' => 'Test account', 'email' => "{$role}@example.test", 'password' => Hash::make('test-password'),
            'role' => $role, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return User::query()->findOrFail($id);
    }
}
