<?php

namespace Tests\Feature;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Tests\TestCase;

class FrameworkSecurityConfigurationTest extends TestCase
{
    public function test_cache_values_disallow_unserializing_php_objects(): void
    {
        $this->assertFalse(config('cache.serializable_classes'));
    }

    public function test_sessions_use_json_serialization(): void
    {
        $this->assertSame('json', config('session.serialization'));
    }

    public function test_sanctum_uses_the_current_request_forgery_middleware(): void
    {
        $this->assertSame(
            PreventRequestForgery::class,
            config('sanctum.middleware.validate_csrf_token'),
        );
    }
}
