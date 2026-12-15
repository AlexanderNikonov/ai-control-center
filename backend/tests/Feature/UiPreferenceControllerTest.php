<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UiPreferenceControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public function test_appearance_is_authenticated_persistent_and_private_to_each_user(): void
    {
        $this->getJson('/api/preferences/appearance')->assertUnauthorized();
        $owner = User::create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'password']);
        $other = User::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => 'password']);

        $this->actingAs($owner)->getJson('/api/preferences/appearance')->assertOk()->assertJsonPath('data.theme', 'system');
        $this->actingAs($owner)->putJson('/api/preferences/appearance', ['theme' => 'dark'])->assertOk()->assertJsonPath('data.theme', 'dark');
        $this->actingAs($owner)->getJson('/api/preferences/appearance')->assertOk()->assertJsonPath('data.theme', 'dark');
        $this->actingAs($other)->getJson('/api/preferences/appearance')->assertOk()->assertJsonPath('data.theme', 'system');
        self::assertSame(1, DB::table('user_preferences')->where('key', 'ui_appearance')->count());
    }

    public function test_appearance_rejects_unknown_theme_values(): void
    {
        $user = User::create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'password']);
        $this->actingAs($user)->putJson('/api/preferences/appearance', ['theme' => 'neon'])->assertUnprocessable();
        self::assertSame(0, DB::table('user_preferences')->where('key', 'ui_appearance')->count());
    }

    public function test_timezone_is_authenticated_persistent_and_private_to_each_user(): void
    {
        $this->getJson('/api/preferences/timezone')->assertUnauthorized();
        $owner = User::create(['name' => 'Owner', 'email' => 'timezone-owner@example.test', 'password' => 'password']);
        $other = User::create(['name' => 'Other', 'email' => 'timezone-other@example.test', 'password' => 'password']);

        $this->actingAs($owner)->getJson('/api/preferences/timezone')->assertOk()->assertJsonPath('data.timezone', 'system');
        $this->actingAs($owner)->putJson('/api/preferences/timezone', ['timezone' => 'Europe/Moscow'])
            ->assertOk()->assertJsonPath('data.timezone', 'Europe/Moscow');
        $this->actingAs($owner)->getJson('/api/preferences/timezone')->assertOk()->assertJsonPath('data.timezone', 'Europe/Moscow');
        $this->actingAs($other)->getJson('/api/preferences/timezone')->assertOk()->assertJsonPath('data.timezone', 'system');
        self::assertSame(1, DB::table('user_preferences')->where('key', 'ui_timezone')->count());
    }

    public function test_timezone_rejects_invalid_identifiers_and_non_string_values(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'timezone-invalid@example.test', 'password' => 'password']);
        $this->actingAs($owner)->putJson('/api/preferences/timezone', ['timezone' => '../../etc/passwd'])->assertUnprocessable();
        $this->actingAs($owner)->putJson('/api/preferences/timezone', ['timezone' => ['UTC']])->assertUnprocessable();
        self::assertSame(0, DB::table('user_preferences')->where('key', 'ui_timezone')->count());
    }

    public function test_refresh_interval_is_authenticated_persistent_and_private_to_each_user(): void
    {
        $this->getJson('/api/preferences/refresh-interval')->assertUnauthorized();
        $this->putJson('/api/preferences/refresh-interval', ['refresh_seconds' => 5])->assertUnauthorized();
        $owner = User::create(['name' => 'Owner', 'email' => 'refresh-owner@example.test', 'password' => 'password']);
        $other = User::create(['name' => 'Other', 'email' => 'refresh-other@example.test', 'password' => 'password']);

        $this->actingAs($owner)->getJson('/api/preferences/refresh-interval')->assertOk()->assertJsonPath('data.refresh_seconds', 10);
        $this->actingAs($owner)->putJson('/api/preferences/refresh-interval', ['refresh_seconds' => 5])
            ->assertOk()->assertJsonPath('data.refresh_seconds', 5);
        $this->actingAs($owner)->getJson('/api/preferences/refresh-interval')->assertOk()->assertJsonPath('data.refresh_seconds', 5);
        $this->actingAs($other)->getJson('/api/preferences/refresh-interval')->assertOk()->assertJsonPath('data.refresh_seconds', 10);
        self::assertSame(1, DB::table('user_preferences')->where('key', 'panel_refresh_seconds')->count());
    }

    public function test_refresh_interval_rejects_unsupported_values(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'refresh-invalid@example.test', 'password' => 'password']);

        $this->actingAs($owner)->putJson('/api/preferences/refresh-interval', ['refresh_seconds' => 60])->assertUnprocessable();
        $this->actingAs($owner)->putJson('/api/preferences/refresh-interval', ['refresh_seconds' => 'fast'])->assertUnprocessable();
        self::assertSame(0, DB::table('user_preferences')->where('key', 'panel_refresh_seconds')->count());
    }

    public function test_refresh_interval_uses_valid_legacy_default_until_a_user_overrides_it(): void
    {
        $now = now('UTC');
        DB::table('settings')->insert([
            'key' => 'panel.refresh_seconds', 'value' => '15', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $owner = User::create(['name' => 'Owner', 'email' => 'refresh-legacy-owner@example.test', 'password' => 'password']);
        $other = User::create(['name' => 'Other', 'email' => 'refresh-legacy-other@example.test', 'password' => 'password']);

        $this->actingAs($owner)->getJson('/api/preferences/refresh-interval')->assertOk()->assertJsonPath('data.refresh_seconds', 15);
        $this->actingAs($owner)->putJson('/api/preferences/refresh-interval', ['refresh_seconds' => 30])
            ->assertOk()->assertJsonPath('data.refresh_seconds', 30);
        $this->actingAs($other)->getJson('/api/preferences/refresh-interval')->assertOk()->assertJsonPath('data.refresh_seconds', 15);
    }
}
