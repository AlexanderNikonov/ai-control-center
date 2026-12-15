<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class AuthenticatedTelemetryRateLimitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public function test_authenticated_api_routes_share_a_per_user_read_budget(): void
    {
        $now = now('UTC');
        $id = DB::table('users')->insertGetId([
            'name' => 'Rate limit test', 'email' => 'rate-limit@example.test',
            'password' => Hash::make('test-password'), 'role' => 'user',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $user = User::query()->findOrFail($id);
        RateLimiter::clear(md5('telemetry-readtelemetry-read:'.$id));

        for ($request = 0; $request < 299; $request++) {
            $this->actingAs($user, 'sanctum')->getJson('/api/auth/me')->assertOk();
        }

        $this->actingAs($user, 'sanctum')->getJson('/api/telemetry/directories/history')->assertOk();
        $this->actingAs($user, 'sanctum')->getJson('/api/auth/me')->assertTooManyRequests();
    }

    public function test_authenticated_api_budget_is_isolated_per_user(): void
    {
        $users = collect(['first', 'second'])->map(function (string $name): User {
            $now = now('UTC');
            $id = DB::table('users')->insertGetId([
                'name' => $name, 'email' => "{$name}@example.test",
                'password' => Hash::make('test-password'), 'role' => 'user',
                'created_at' => $now, 'updated_at' => $now,
            ]);

            return User::query()->findOrFail($id);
        });

        for ($request = 0; $request < 300; $request++) {
            $this->actingAs($users[0], 'sanctum')->getJson('/api/auth/me')->assertOk();
        }
        $this->actingAs($users[0], 'sanctum')->getJson('/api/auth/me')->assertTooManyRequests();
        $this->actingAs($users[1], 'sanctum')->getJson('/api/auth/me')->assertOk();
    }
}
