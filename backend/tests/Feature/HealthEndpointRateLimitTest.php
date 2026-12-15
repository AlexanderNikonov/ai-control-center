<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class HealthEndpointRateLimitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
        RateLimiter::clear('127.0.0.1');
    }

    public function test_public_health_endpoint_is_limited_per_client(): void
    {
        for ($request = 0; $request < 60; $request++) {
            $this->getJson('/api/health')->assertOk()->assertJsonPath('status', 'healthy');
        }

        $this->getJson('/api/health')->assertTooManyRequests();
    }
}
