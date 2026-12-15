<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TableColumnPreferenceControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public function test_column_preferences_are_authenticated_persistent_and_private_per_user_and_table(): void
    {
        $this->getJson('/api/preferences/table-columns?table=gpus')->assertUnauthorized();
        $owner = User::create(['name' => 'Owner', 'email' => 'columns-owner@example.test', 'password' => 'password']);
        $other = User::create(['name' => 'Other', 'email' => 'columns-other@example.test', 'password' => 'password']);

        $this->actingAs($owner)->getJson('/api/preferences/table-columns?table=gpus')->assertOk()
            ->assertJsonPath('data.visible.0', 'name')->assertJsonPath('data.visible.8', 'pcie');
        $this->actingAs($owner)->putJson('/api/preferences/table-columns', [
            'table' => 'gpus', 'visible' => ['name', 'vram', 'temperature'],
        ])->assertOk()->assertJsonPath('data.visible.1', 'vram');
        $this->actingAs($owner)->getJson('/api/preferences/table-columns?table=gpus')->assertOk()
            ->assertJsonPath('data.visible', ['name', 'vram', 'temperature']);
        $this->actingAs($owner)->getJson('/api/preferences/table-columns?table=requests')->assertOk()
            ->assertJsonPath('data.visible.0', 'started');
        $this->actingAs($owner)->getJson('/api/preferences/table-columns?table=model_compare')->assertOk()
            ->assertJsonPath('data.visible.0', 'model')->assertJsonPath('data.visible.6', 'transitions');
        $this->actingAs($owner)->putJson('/api/preferences/table-columns', [
            'table' => 'model_compare', 'visible' => ['status', 'prefill'],
        ])->assertOk()->assertJsonPath('data.visible', ['status', 'prefill']);
        $this->actingAs($owner)->getJson('/api/preferences/table-columns?table=model_compare')->assertOk()
            ->assertJsonPath('data.visible', ['status', 'prefill']);
        $this->actingAs($other)->getJson('/api/preferences/table-columns?table=gpus')->assertOk()
            ->assertJsonPath('data.visible.0', 'name')->assertJsonPath('data.visible.8', 'pcie');
        self::assertSame(2, DB::table('user_preferences')->where('key', 'like', 'table_columns:%')->count());
    }

    public function test_column_preferences_reject_unknown_tables_columns_empty_and_duplicates(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'columns-invalid@example.test', 'password' => 'password']);
        $this->actingAs($owner)->getJson('/api/preferences/table-columns?table=arbitrary')->assertUnprocessable();
        $this->actingAs($owner)->putJson('/api/preferences/table-columns', [
            'table' => 'gpus', 'visible' => ['name', 'authorization'],
        ])->assertUnprocessable();
        $this->actingAs($owner)->putJson('/api/preferences/table-columns', [
            'table' => 'gpus', 'visible' => ['name', 'name'],
        ])->assertUnprocessable();
        $this->actingAs($owner)->putJson('/api/preferences/table-columns', [
            'table' => 'gpus', 'visible' => [],
        ])->assertUnprocessable();
        self::assertSame(0, DB::table('user_preferences')->count());
    }
}
