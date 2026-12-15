<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GpuFilterPreferenceControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public function test_gpu_filters_are_authenticated_persistent_and_private_per_user(): void
    {
        $this->getJson('/api/preferences/gpu-filters')->assertUnauthorized();
        $owner = User::create(['name' => 'Owner', 'email' => 'gpu-filters-owner@example.test', 'password' => 'password']);
        $other = User::create(['name' => 'Other', 'email' => 'gpu-filters-other@example.test', 'password' => 'password']);
        $filters = $this->filters();

        $this->actingAs($owner)->getJson('/api/preferences/gpu-filters')->assertOk()
            ->assertJsonPath('data.activity', 'all')->assertJsonPath('data.heatmap_period', '1h');
        $this->actingAs($owner)->putJson('/api/preferences/gpu-filters', $filters)->assertOk()
            ->assertJsonPath('data.search', 'P104')->assertJsonPath('data.compare_open', true);
        $this->actingAs($owner)->getJson('/api/preferences/gpu-filters')->assertOk()
            ->assertJsonPath('data.sort', 'temperature')->assertJsonPath('data.selected_uuids.1', 'GPU-b');
        $this->actingAs($other)->getJson('/api/preferences/gpu-filters')->assertOk()
            ->assertJsonPath('data.search', '')->assertJsonPath('data.selected_uuids', []);
        self::assertSame(1, DB::table('user_preferences')->count());
    }

    public function test_gpu_filter_preferences_reject_unbounded_or_unknown_values(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'gpu-filters-invalid@example.test', 'password' => 'password']);
        $this->actingAs($owner)->putJson('/api/preferences/gpu-filters', array_merge($this->filters(), ['activity' => 'root']))->assertUnprocessable();
        $this->actingAs($owner)->putJson('/api/preferences/gpu-filters', array_merge($this->filters(), ['search' => str_repeat('x', 101)]))->assertUnprocessable();
        $this->actingAs($owner)->putJson('/api/preferences/gpu-filters', array_merge($this->filters(), ['selected_uuids' => ['../../secrets']]))->assertUnprocessable();
        $this->actingAs($owner)->putJson('/api/preferences/gpu-filters', array_merge($this->filters(), ['selected_uuids' => ['GPU-a', 'GPU-a']]))->assertUnprocessable();
        self::assertSame(0, DB::table('user_preferences')->count());
    }

    public function test_partial_legacy_updates_preserve_omitted_filter_fields(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'gpu-filters-partial@example.test', 'password' => 'password']);
        $this->actingAs($owner)->putJson('/api/preferences/gpu-filters', $this->filters())->assertOk();

        $this->actingAs($owner)->putJson('/api/preferences/gpu-filters', ['activity' => 'idle'])->assertOk()
            ->assertJsonPath('data.activity', 'idle')
            ->assertJsonPath('data.search', 'P104')
            ->assertJsonPath('data.selected_uuids.1', 'GPU-b')
            ->assertJsonPath('data.heatmap_period', '24h');

        self::assertSame(1, DB::table('user_preferences')->count());
    }

    public function test_explicit_nulls_from_legacy_clients_preserve_existing_filters(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'gpu-filters-null@example.test', 'password' => 'password']);
        $this->actingAs($owner)->putJson('/api/preferences/gpu-filters', $this->filters())->assertOk();

        $this->actingAs($owner)->putJson('/api/preferences/gpu-filters', [
            'search' => null,
            'selected_uuids' => null,
            'activity' => 'idle',
        ])->assertOk()
            ->assertJsonPath('data.search', 'P104')
            ->assertJsonPath('data.selected_uuids.1', 'GPU-b')
            ->assertJsonPath('data.activity', 'idle');
    }

    public function test_partial_gpu_filter_update_uses_defaults_when_no_preference_exists(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'gpu-filters-partial-default@example.test', 'password' => 'password']);
        $this->actingAs($owner)->putJson('/api/preferences/gpu-filters', ['view' => 'table'])->assertOk()
            ->assertJsonPath('data.view', 'table')
            ->assertJsonPath('data.search', '')
            ->assertJsonPath('data.selected_uuids', [])
            ->assertJsonPath('data.activity', 'all');
    }

    private function filters(): array
    {
        return [
            'search' => 'P104', 'activity' => 'active', 'sort' => 'temperature', 'view' => 'table',
            'selected_uuids' => ['GPU-a', 'GPU-b'], 'compare_open' => true,
            'heatmap_metric' => 'memory', 'heatmap_period' => '24h',
        ];
    }
}
