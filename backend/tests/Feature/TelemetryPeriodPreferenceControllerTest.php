<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TelemetryPeriodPreferenceControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public function test_period_is_authenticated_persistent_normalized_to_utc_and_private_per_user(): void
    {
        $this->getJson('/api/preferences/telemetry-period')->assertUnauthorized();
        $owner = User::create(['name' => 'Owner', 'email' => 'period-owner@example.test', 'password' => 'password']);
        $other = User::create(['name' => 'Other', 'email' => 'period-other@example.test', 'password' => 'password']);

        $this->actingAs($owner)->getJson('/api/preferences/telemetry-period')->assertOk()->assertJsonPath('data', null);
        $range = ['period' => 'custom', 'from' => '2026-12-13T10:00:00.000+03:00', 'to' => '2026-12-13T11:30:00.000+03:00'];
        $this->actingAs($owner)->putJson('/api/preferences/telemetry-period', $range)->assertOk()
            ->assertJsonPath('data.period', 'custom')->assertJsonPath('data.from', '2026-12-13T07:00:00.000Z')
            ->assertJsonPath('data.to', '2026-12-13T08:30:00.000Z');
        $this->actingAs($owner)->getJson('/api/preferences/telemetry-period')->assertOk()
            ->assertJsonPath('data.period', 'custom')->assertJsonPath('data.from', '2026-12-13T07:00:00.000Z');
        $this->actingAs($other)->getJson('/api/preferences/telemetry-period')->assertOk()->assertJsonPath('data', null);
        self::assertSame(1, DB::table('user_preferences')->count());
    }

    public function test_period_rejects_unknown_period_and_invalid_or_reversed_timestamps(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'period-invalid@example.test', 'password' => 'password']);
        $this->actingAs($owner)->putJson('/api/preferences/telemetry-period', [
            'period' => 'forever', 'from' => '2026-12-13T11:00:00Z', 'to' => '2026-12-13T10:00:00Z',
        ])->assertUnprocessable();
        $this->actingAs($owner)->putJson('/api/preferences/telemetry-period', [
            'period' => 'custom', 'from' => 'invalid', 'to' => '2026-12-13T10:00:00Z',
        ])->assertUnprocessable();
        $this->actingAs($owner)->putJson('/api/preferences/telemetry-period', [
            'period' => 'custom', 'from' => '2026-12-13T11:00:00Z', 'to' => '2026-12-13T10:00:00Z',
        ])->assertUnprocessable();
        self::assertSame(0, DB::table('user_preferences')->count());
    }
}
