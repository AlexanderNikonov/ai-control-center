<?php

namespace App\Http\Controllers;

use App\Models\GpuMetric;
use App\Services\HostAgentClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class GpuController extends Controller
{
    /**
     * Get all GPU metrics
     */
    public function metrics(): JsonResponse
    {
        $gpuMetrics = GpuMetric::latest()->limit(100)->get();

        return response()->json([
            'success' => true,
            'data' => $gpuMetrics,
        ]);
    }

    /**
     * Get latest GPU metrics
     */
    public function latestMetrics(): JsonResponse
    {
        $latestMetrics = GpuMetric::latest()->first();

        return response()->json([
            'success' => true,
            'data' => $latestMetrics,
        ]);
    }

    /**
     * Get GPU metrics history
     */
    public function historyMetrics(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'hours' => ['nullable', 'integer', 'min:1', 'max:720'],
            'minutes' => ['nullable', 'integer', 'min:1', 'max:43200'],
        ]);
        if (isset($validated['hours'], $validated['minutes'])) {
            return response()->json(['message' => 'Укажите только один параметр периода: hours или minutes.'], 422);
        }
        $cutoff = isset($validated['hours'])
            ? now()->subHours((int) $validated['hours'])
            : now()->subMinutes((int) ($validated['minutes'] ?? 60));

        $history = GpuMetric::where('created_at', '>=', $cutoff)
            ->orderBy('created_at', 'desc')
            ->limit(1000)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $history,
        ]);
    }

    /**
     * Get detailed GPU info from nvidia-smi
     */
    public function gpuInfo(HostAgentClient $hostAgent): JsonResponse
    {
        try {
            $payload = $hostAgent->get('/v1/gpus');
            $payload['data'] = array_map(static fn (array $gpu): array => [
                'id' => (string) ($gpu['uuid'] ?? $gpu['index']),
                'gpu_index' => $gpu['index'] ?? null,
                'gpu_name' => $gpu['name'] ?? 'Unknown GPU',
                'gpu_uuid' => $gpu['uuid'] ?? null,
                'pci_bus_id' => $gpu['pci_bus_id'] ?? null,
                'driver_version' => $gpu['driver_version'] ?? null,
                'compute_capability' => $gpu['compute_capability'] ?? null,
                'temperature' => $gpu['temperature'] ?? null,
                'power_usage' => $gpu['power_usage'] ?? null,
                'power_limit' => $gpu['power_limit'] ?? null,
                'memory_total' => $gpu['memory_total'] ?? null,
                'memory_used' => $gpu['memory_used'] ?? null,
                'memory_free' => $gpu['memory_free'] ?? null,
                'gpu_utilization' => $gpu['gpu_utilization'] ?? null,
                'pstate' => $gpu['pstate'] ?? null,
                'fan_speed' => $gpu['fan_speed'] ?? null,
                'created_at' => $payload['updated_at'] ?? null,
            ], $payload['data']);

            return response()->json($payload);
        } catch (Throwable $exception) {
            Log::warning('Control Center GPU telemetry is unavailable.', [
                'exception' => $exception::class,
            ]);

            return response()->json([
                'success' => false,
                'error' => 'Телеметрия GPU временно недоступна.',
                'source' => 'host-agent',
            ], 503);
        }
    }
}
