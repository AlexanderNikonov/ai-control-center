<?php

namespace Tests\Unit;

use App\Services\HostAgentClient;
use App\Services\HostAgentUnavailableException;
use Tests\TestCase;

class HostAgentClientTest extends TestCase
{
    public function test_kernel_event_route_and_cursor_query_are_allowed(): void
    {
        config(['services.host_agent.socket' => '/run/does-not-exist/host-agent.sock']);

        try {
            app(HostAgentClient::class)->get('/v1/kernel-events?limit=10&cursor=cursor_1');
            self::fail('A missing test socket should fail after route validation.');
        } catch (HostAgentUnavailableException $exception) {
            self::assertSame('Host Agent socket is unavailable.', $exception->getMessage());
        }
    }

    public function test_kernel_event_query_rejects_untrusted_parameters(): void
    {
        config(['services.host_agent.socket' => '/run/does-not-exist/host-agent.sock']);

        $this->expectException(HostAgentUnavailableException::class);
        $this->expectExceptionMessage('Invalid Host Agent journal parameters.');

        app(HostAgentClient::class)->get('/v1/kernel-events?cursor=unsafe%2Fvalue');
    }

    public function test_model_request_event_route_and_cursor_query_are_allowed(): void
    {
        config(['services.host_agent.socket' => '/run/does-not-exist/host-agent.sock']);
        $this->expectException(HostAgentUnavailableException::class);
        $this->expectExceptionMessage('Host Agent socket is unavailable.');
        app(HostAgentClient::class)->get('/v1/model-request-events?limit=10&cursor=cursor_1');
    }

    public function test_model_request_event_route_rejects_untrusted_query_values(): void
    {
        config(['services.host_agent.socket' => '/run/does-not-exist/host-agent.sock']);
        $this->expectException(HostAgentUnavailableException::class);
        $this->expectExceptionMessage('Invalid Host Agent journal parameters.');
        app(HostAgentClient::class)->get('/v1/model-request-events?cursor=unsafe%2Fvalue');
    }

    public function test_fixed_storage_size_route_is_allowed_but_cannot_accept_a_path_query(): void
    {
        config(['services.host_agent.socket' => '/run/does-not-exist/host-agent.sock']);
        try {
            app(HostAgentClient::class)->get('/v1/storage-sizes');
            self::fail('A missing test socket should fail after fixed route validation.');
        } catch (HostAgentUnavailableException $exception) {
            self::assertSame('Host Agent socket is unavailable.', $exception->getMessage());
        }

        $this->expectException(HostAgentUnavailableException::class);
        $this->expectExceptionMessage('Unsupported Host Agent route.');
        app(HostAgentClient::class)->get('/v1/storage-sizes?path=/etc/passwd');
    }
}
