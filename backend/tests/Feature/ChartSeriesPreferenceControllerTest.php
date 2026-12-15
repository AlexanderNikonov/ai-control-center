<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ChartSeriesPreferenceControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public function test_chart_series_visibility_is_authenticated_persistent_and_private_per_user(): void
    {
        $this->getJson('/api/preferences/chart-series')->assertUnauthorized();
        $owner = User::create(['name' => 'Owner', 'email' => 'chart-owner@example.test', 'password' => 'password']);
        $other = User::create(['name' => 'Other', 'email' => 'chart-other@example.test', 'password' => 'password']);
        $key = '/gpu/uuid-1:Загрузка GPU:%';

        $this->actingAs($owner)->getJson('/api/preferences/chart-series')->assertOk()->assertExactJson(['success' => true, 'data' => []]);
        $this->actingAs($owner)->putJson('/api/preferences/chart-series', ['key' => $key, 'hidden' => ['GPU 1', 'GPU 2']])
            ->assertOk()->assertJsonPath('data.key', $key)->assertJsonPath('data.hidden.1', 'GPU 2');
        $this->actingAs($owner)->getJson('/api/preferences/chart-series')->assertOk()
            ->assertJsonPath('data.'.$key.'.0', 'GPU 1')->assertJsonPath('data.'.$key.'.1', 'GPU 2');
        $this->actingAs($owner)->putJson('/api/preferences/chart-series', ['key' => $key, 'hidden' => []])
            ->assertOk()->assertJsonPath('data.hidden', []);
        $this->actingAs($owner)->getJson('/api/preferences/chart-series')->assertOk()->assertJsonPath('data.'.$key, []);
        $this->actingAs($other)->getJson('/api/preferences/chart-series')->assertOk()->assertExactJson(['success' => true, 'data' => []]);
        self::assertSame(1, DB::table('user_preferences')->count());
        self::assertSame(77, strlen((string) DB::table('user_preferences')->value('key')));
    }

    public function test_chart_series_visibility_rejects_empty_keys_duplicate_names_and_oversized_values(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'chart-invalid@example.test', 'password' => 'password']);
        $this->actingAs($owner)->putJson('/api/preferences/chart-series', ['key' => ' ', 'hidden' => []])->assertUnprocessable();
        $this->actingAs($owner)->putJson('/api/preferences/chart-series', ['key' => 'chart', 'hidden' => ['GPU 1', 'GPU 1']])->assertUnprocessable();
        $this->actingAs($owner)->putJson('/api/preferences/chart-series', ['key' => 'chart', 'hidden' => array_fill(0, 81, 'GPU')])->assertUnprocessable();
        self::assertSame(0, DB::table('user_preferences')->count());
    }
}
