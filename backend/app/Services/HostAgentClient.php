<?php

namespace App\Services;

use JsonException;
use RuntimeException;
use Throwable;

final class HostAgentUnavailableException extends RuntimeException {}

final class HostAgentClient implements HostAgentReader
{
    private const ALLOWED_PATHS = [
        '/v1/health',
        '/v1/system',
        '/v1/gpus',
        '/v1/gpu-processes',
        '/v1/services',
        '/v1/container-cgroups',
        '/v1/journal/events',
        '/v1/kernel-events',
        '/v1/model-request-events',
        '/v1/storage-sizes',
    ];

    public function get(string $path): array
    {
        $route = parse_url($path, PHP_URL_PATH);
        $query = parse_url($path, PHP_URL_QUERY);
        $journalRoutes = ['/v1/journal/events', '/v1/kernel-events', '/v1/model-request-events'];
        if (! is_string($route) || ! in_array($route, self::ALLOWED_PATHS, true)
            || ($query !== null && ! in_array($route, $journalRoutes, true))) {
            throw new HostAgentUnavailableException('Unsupported Host Agent route.');
        }
        if (in_array($route, $journalRoutes, true) && $query !== null) {
            parse_str($query, $parameters);
            if (array_diff(array_keys($parameters), ['cursor', 'limit']) !== []
                || (isset($parameters['cursor']) && (! is_string($parameters['cursor']) || strlen($parameters['cursor']) > 512 || ! preg_match('/\A[A-Za-z0-9;=:_-]+\z/', $parameters['cursor'])))
                || (isset($parameters['limit']) && (! is_string($parameters['limit']) || ! ctype_digit($parameters['limit']) || (int) $parameters['limit'] < 1 || (int) $parameters['limit'] > 100))) {
                throw new HostAgentUnavailableException('Invalid Host Agent journal parameters.');
            }
        }

        $socketPath = (string) config('services.host_agent.socket');
        if ($socketPath === '' || ! str_starts_with($socketPath, '/')) {
            throw new HostAgentUnavailableException('Host Agent socket is not configured.');
        }

        $errno = 0;
        $errstr = '';
        $timeout = (float) config('services.host_agent.timeout', 2.0);
        $stream = @stream_socket_client(
            'unix://'.$socketPath,
            $errno,
            $errstr,
            $timeout,
            STREAM_CLIENT_CONNECT,
        );

        if (! is_resource($stream)) {
            throw new HostAgentUnavailableException('Host Agent socket is unavailable.');
        }

        stream_set_timeout($stream, (int) $timeout, (int) (($timeout - (int) $timeout) * 1_000_000));

        try {
            $request = "GET {$path} HTTP/1.1\r\n"
                ."Host: localhost\r\n"
                ."Accept: application/json\r\n"
                ."Connection: close\r\n"
                ."Content-Length: 0\r\n\r\n";

            $offset = 0;
            while ($offset < strlen($request)) {
                $written = fwrite($stream, substr($request, $offset));
                if ($written === false || $written === 0) {
                    throw new HostAgentUnavailableException('Host Agent request could not be written.');
                }
                $offset += $written;
            }

            $response = stream_get_contents($stream);
            $metadata = stream_get_meta_data($stream);
            if (($metadata['timed_out'] ?? false) || $response === false) {
                throw new HostAgentUnavailableException('Host Agent request timed out.');
            }
        } catch (Throwable $exception) {
            fclose($stream);
            if ($exception instanceof HostAgentUnavailableException) {
                throw $exception;
            }

            throw new HostAgentUnavailableException('Host Agent request failed.', previous: $exception);
        }

        fclose($stream);

        [$headers, $body] = array_pad(explode("\r\n\r\n", $response, 2), 2, '');
        if (! preg_match('/^HTTP\/1\.[01] ([0-9]{3})\b/', $headers, $matches)) {
            throw new HostAgentUnavailableException('Host Agent returned an invalid response.');
        }

        if ((int) $matches[1] !== 200) {
            throw new HostAgentUnavailableException('Host Agent rejected the telemetry request.');
        }

        try {
            $payload = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new HostAgentUnavailableException('Host Agent returned invalid JSON.', previous: $exception);
        }

        if (! is_array($payload) || ($payload['success'] ?? false) !== true || ! array_key_exists('data', $payload)) {
            throw new HostAgentUnavailableException('Host Agent returned an invalid payload.');
        }

        return $payload;
    }
}
