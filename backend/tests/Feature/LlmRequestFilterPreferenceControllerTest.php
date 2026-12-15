<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LlmRequestFilterPreferenceControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public function test_request_filters_are_authenticated_persistent_and_private_per_user(): void
    {
        $this->getJson('/api/preferences/llm-request-filters')->assertUnauthorized();
        $owner = User::create(['name' => 'Owner', 'email' => 'request-filter-owner@example.test', 'password' => 'password']);
        $other = User::create(['name' => 'Other', 'email' => 'request-filter-other@example.test', 'password' => 'password']);
        $filters = [
            'model_id' => 'qwen4-original', 'status' => 'error', 'endpoint' => 'responses',
            'client_source' => 'opencode', 'request_id' => 'req_01HABC-123',
        ];

        $this->actingAs($owner)->getJson('/api/preferences/llm-request-filters')->assertOk()
            ->assertJsonPath('data.model_id', '')->assertJsonPath('data.request_id', '');
        $this->actingAs($owner)->putJson('/api/preferences/llm-request-filters', $filters)->assertOk()
            ->assertJsonPath('data.model_id', 'qwen4-original')->assertJsonPath('data.client_source', 'opencode');
        $this->actingAs($owner)->getJson('/api/preferences/llm-request-filters')->assertOk()
            ->assertJsonPath('data.status', 'error')->assertJsonPath('data.endpoint', 'responses')
            ->assertJsonPath('data.request_id', 'req_01HABC-123');
        $this->actingAs($other)->getJson('/api/preferences/llm-request-filters')->assertOk()
            ->assertJsonPath('data.model_id', '')->assertJsonPath('data.client_source', '');
        self::assertSame(1, DB::table('user_preferences')->count());
    }

    public function test_request_filters_reject_unknown_enums_oversized_and_unsafe_identifiers(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'request-filter-invalid@example.test', 'password' => 'password']);

        $this->actingAs($owner)->putJson('/api/preferences/llm-request-filters', ['status' => 'root'])->assertUnprocessable();
        $this->actingAs($owner)->putJson('/api/preferences/llm-request-filters', ['endpoint' => 'admin'])->assertUnprocessable();
        $this->actingAs($owner)->putJson('/api/preferences/llm-request-filters', ['client_source' => '203.0.113.1'])->assertUnprocessable();
        $this->actingAs($owner)->putJson('/api/preferences/llm-request-filters', ['request_id' => str_repeat('x', 65)])->assertUnprocessable();
        $this->actingAs($owner)->putJson('/api/preferences/llm-request-filters', ['model_id' => '../secrets'])->assertUnprocessable();
        self::assertSame(0, DB::table('user_preferences')->count());
    }
}
