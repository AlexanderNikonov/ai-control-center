<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class TelemetryAuthorizationMatrixTest extends TestCase
{
    use RefreshDatabase;

    public function test_private_telemetry_exports_admin_and_legacy_routes_require_authentication(): void
    {
        $routes = [
            ['GET', '/api/auth/me'], ['POST', '/api/auth/logout'],
            ['GET', '/api/info'], ['GET', '/api/system/metrics'], ['GET', '/api/system/metrics/latest'], ['GET', '/api/system/metrics/history'],
            ['GET', '/api/gpu/metrics'], ['GET', '/api/gpu/metrics/latest'], ['GET', '/api/gpu/metrics/history'], ['GET', '/api/gpu/info'],
            ['GET', '/api/gpu/labels'], ['PUT', '/api/gpu/labels/GPU-TEST-UUID'],
            ['GET', '/api/preferences/gpu-filters'], ['PUT', '/api/preferences/gpu-filters'],
            ['GET', '/api/preferences/dashboard'], ['PUT', '/api/preferences/dashboard'],
            ['GET', '/api/preferences/chart-series'], ['PUT', '/api/preferences/chart-series'],
            ['GET', '/api/preferences/telemetry-period'], ['PUT', '/api/preferences/telemetry-period'],
            ['GET', '/api/preferences/appearance'], ['PUT', '/api/preferences/appearance'],
            ['GET', '/api/preferences/timezone'], ['PUT', '/api/preferences/timezone'],
            ['GET', '/api/preferences/refresh-interval'], ['PUT', '/api/preferences/refresh-interval'],
            ['GET', '/api/preferences/table-columns'], ['PUT', '/api/preferences/table-columns'],
            ['GET', '/api/preferences/llm-request-filters'], ['PUT', '/api/preferences/llm-request-filters'],
            ['GET', '/api/telemetry/status'], ['GET', '/api/telemetry/export'], ['GET', '/api/telemetry/latest'], ['GET', '/api/telemetry/snapshot'],
            ['GET', '/api/telemetry/system/history'], ['GET', '/api/telemetry/cpu-cores/history'], ['GET', '/api/telemetry/network/history'],
            ['GET', '/api/telemetry/directories/history'],
            ['GET', '/api/telemetry/disks/history'], ['GET', '/api/telemetry/filesystems/latest'], ['GET', '/api/telemetry/filesystems/history'],
            ['GET', '/api/telemetry/services/history'], ['GET', '/api/telemetry/services/transitions'], ['GET', '/api/telemetry/services/ai-llama-server.service/history'],
            ['GET', '/api/telemetry/containers/latest'], ['GET', '/api/telemetry/containers/history'], ['GET', '/api/telemetry/containers/transitions'],
            ['GET', '/api/telemetry/journal/events'], ['GET', '/api/telemetry/journal/events/export'],
            ['GET', '/api/llm/requests'], ['GET', '/api/llm/requests/export'], ['GET', '/api/alerts'],
            ['GET', '/api/admin/storage'], ['PUT', '/api/admin/storage/retention'],
            ['GET', '/api/admin/collector-settings'], ['PUT', '/api/admin/collector-settings'],
            ['PUT', '/api/alerts/rules/gpu_temperature'], ['POST', '/api/alerts/incidents/1/acknowledge'],
            ['GET', '/api/telemetry/energy/history'], ['GET', '/api/telemetry/energy/settings'], ['PUT', '/api/telemetry/energy/settings'],
            ['GET', '/api/telemetry/gpus/history'], ['GET', '/api/telemetry/gpus/GPU-TEST-UUID/history'],
            ['GET', '/api/telemetry/gpus/GPU-TEST-UUID/processes'], ['GET', '/api/telemetry/gpu-processes/1/history'],
            ['GET', '/api/models'], ['GET', '/api/models/qwen4-original/history'], ['GET', '/api/models/qwen4-original/events'],
            ['GET', '/api/services'], ['GET', '/api/docker/stats'], ['GET', '/api/docker/containers'],
            ['POST', '/api/services/example/status'], ['POST', '/api/docker/containers/example/status'], ['DELETE', '/api/docker/containers/example'],
            ['GET', '/api/settings'], ['POST', '/api/settings'],
        ];

        foreach ($routes as [$method, $uri]) {
            $response = match ($method) {
                'GET' => $this->getJson($uri),
                'PUT' => $this->putJson($uri, []),
                'POST' => $this->postJson($uri, []),
                'DELETE' => $this->deleteJson($uri),
            };

            $response->assertUnauthorized();
        }

        self::assertGreaterThanOrEqual(60, count($routes));
    }

    public function test_only_health_and_login_are_public_api_routes(): void
    {
        $publicRoutes = ['GET api/health', 'POST api/auth/login'];
        $apiRoutes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with($route->uri(), 'api/'));

        self::assertNotEmpty($apiRoutes);
        foreach ($apiRoutes as $route) {
            $key = $route->methods()[0].' '.$route->uri();
            if (in_array($key, $publicRoutes, true)) {
                self::assertNotContains('auth:sanctum', $route->middleware(), $key);

                continue;
            }

            self::assertContains('auth:sanctum', $route->middleware(), $key.' must require Sanctum');
        }
    }

    public function test_legacy_docker_and_service_controls_are_explicitly_unavailable(): void
    {
        $user = User::create([
            'name' => 'Route Safety Tester',
            'email' => 'route-safety@example.test',
            'password' => Hash::make('test-only-password'),
            'role' => 'admin',
        ]);
        $routes = [
            ['GET', '/api/docker/stats'],
            ['GET', '/api/docker/containers'],
            ['POST', '/api/services/example/status'],
            ['POST', '/api/docker/containers/example/status'],
            ['DELETE', '/api/docker/containers/example'],
        ];

        foreach ($routes as [$method, $uri]) {
            $response = match ($method) {
                'GET' => $this->actingAs($user, 'sanctum')->getJson($uri),
                'POST' => $this->actingAs($user, 'sanctum')->postJson($uri, []),
                'DELETE' => $this->actingAs($user, 'sanctum')->deleteJson($uri),
            };

            $response->assertStatus(503)
                ->assertJsonPath('source', 'docker-socket-disabled');
        }
    }

    public function test_every_state_changing_api_route_has_a_rate_limiter(): void
    {
        $stateChangingMethods = ['POST', 'PUT', 'PATCH', 'DELETE'];
        $apiRoutes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with($route->uri(), 'api/'))
            ->filter(fn ($route) => array_intersect($stateChangingMethods, $route->methods()) !== []);

        self::assertNotEmpty($apiRoutes);
        foreach ($apiRoutes as $route) {
            $hasRateLimiter = collect($route->middleware())
                ->contains(fn (string $middleware) => str_starts_with($middleware, 'throttle:'));

            self::assertTrue($hasRateLimiter, $route->uri().' must have a rate limiter');
        }
    }
}
