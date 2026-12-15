<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DashboardPreferenceControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public function test_dashboard_layout_is_authenticated_persistent_and_private_to_each_user(): void
    {
        self::assertSame(401, $this->getJson('/api/preferences/dashboard')->getStatusCode());

        $owner = User::create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'password']);
        $other = User::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => 'password']);
        $this->actingAs($owner)->getJson('/api/preferences/dashboard')->assertOk()
            ->assertJsonPath('data.layout', 'balanced')->assertJsonPath('data.visible.0', 'summary');

        $preferences = [
            'order' => ['events', 'summary', 'ai-platform', 'gpus', 'system', 'history'],
            'visible' => ['events', 'summary', 'gpus'],
            'layout' => 'wide',
        ];
        $this->actingAs($owner)->putJson('/api/preferences/dashboard', $preferences)->assertOk()->assertJsonPath('data.layout', 'wide');
        $this->actingAs($owner)->getJson('/api/preferences/dashboard')->assertOk()->assertJsonPath('data.order.0', 'events');
        $this->actingAs($other)->getJson('/api/preferences/dashboard')->assertOk()
            ->assertJsonPath('data.layout', 'balanced')->assertJsonPath('data.visible.0', 'summary');
        self::assertSame(1, DB::table('user_preferences')->count());
    }

    public function test_dashboard_layout_rejects_unknown_duplicate_or_empty_widgets(): void
    {
        $user = User::create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'password']);
        $this->actingAs($user)->putJson('/api/preferences/dashboard', [
            'order' => ['summary', 'summary', 'ai-platform', 'events', 'gpus', 'system'],
            'visible' => ['summary'], 'layout' => 'balanced',
        ])->assertUnprocessable();
        $this->actingAs($user)->putJson('/api/preferences/dashboard', [
            'order' => ['summary', 'ai-platform', 'events', 'gpus', 'system', 'history'],
            'visible' => ['arbitrary-component'], 'layout' => 'balanced',
        ])->assertUnprocessable();
        $this->actingAs($user)->putJson('/api/preferences/dashboard', [
            'order' => ['summary', 'ai-platform', 'events', 'gpus', 'system', 'history'],
            'visible' => [], 'layout' => 'balanced',
        ])->assertUnprocessable();
        self::assertSame(0, DB::table('user_preferences')->count());
    }
}
