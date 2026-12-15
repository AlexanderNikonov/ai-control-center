<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CollectorSettingsControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public function test_collection_interval_is_admin_only_and_persisted_within_safe_bounds(): void
    {
        $this->getJson('/api/admin/collector-settings')->assertUnauthorized();
        $this->putJson('/api/admin/collector-settings', ['system_gpu_interval_seconds' => 15])->assertUnauthorized();

        $user = User::create(['name' => 'User', 'email' => 'collector-user@example.test', 'password' => 'password']);
        $this->actingAs($user)->getJson('/api/admin/collector-settings')->assertForbidden();
        $this->actingAs($user)->putJson('/api/admin/collector-settings', ['system_gpu_interval_seconds' => 15])->assertForbidden();

        $admin = User::create(['name' => 'Admin', 'email' => 'collector-admin@example.test', 'password' => 'password', 'role' => 'admin']);
        $this->actingAs($admin)->getJson('/api/admin/collector-settings')
            ->assertOk()->assertJsonPath('data.system_gpu_interval_seconds', 5);
        $this->actingAs($admin)->putJson('/api/admin/collector-settings', ['system_gpu_interval_seconds' => 15])
            ->assertOk()->assertJsonPath('data.system_gpu_interval_seconds', 15);

        self::assertSame('15', DB::table('settings')->where('key', 'telemetry.collection_interval_seconds')->value('value'));
    }

    public function test_collection_interval_rejects_values_outside_five_to_thirty_seconds(): void
    {
        $admin = User::create(['name' => 'Admin', 'email' => 'collector-range-admin@example.test', 'password' => 'password', 'role' => 'admin']);

        $this->actingAs($admin)->putJson('/api/admin/collector-settings', ['system_gpu_interval_seconds' => 4])->assertUnprocessable();
        $this->actingAs($admin)->putJson('/api/admin/collector-settings', ['system_gpu_interval_seconds' => 31])->assertUnprocessable();
        self::assertSame(0, DB::table('settings')->where('key', 'telemetry.collection_interval_seconds')->count());
    }
}
