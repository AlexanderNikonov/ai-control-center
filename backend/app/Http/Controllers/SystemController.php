<?php

namespace App\Http\Controllers;

use App\Models\SystemMetric;
use App\Services\HostAgentClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class SystemController extends Controller
{
    /**
     * Get system metrics from database
     */
    public function metrics(): JsonResponse
    {
        $systemMetrics = SystemMetric::latest()->limit(100)->get();

        return response()->json([
            'success' => true,
            'data' => $systemMetrics,
        ]);
    }

    /**
     * Get latest system metrics
     */
    public function latestMetrics(): JsonResponse
    {
        $latestMetrics = SystemMetric::latest()->first();

        return response()->json([
            'success' => true,
            'data' => $latestMetrics,
        ]);
    }

    /**
     * Get system metrics history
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

        $history = SystemMetric::where('created_at', '>=', $cutoff)
            ->orderBy('created_at', 'desc')
            ->limit(1000)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $history,
        ]);
    }

    /**
     * Get detailed system info
     */
    public function info(HostAgentClient $hostAgent): JsonResponse
    {
        try {
            return response()->json($hostAgent->get('/v1/system'));
        } catch (Throwable $exception) {
            return $this->hostAgentUnavailable('system', $exception);
        }
    }

    public function services(HostAgentClient $hostAgent): JsonResponse
    {
        try {
            return response()->json($hostAgent->get('/v1/services'));
        } catch (Throwable $exception) {
            return $this->hostAgentUnavailable('services', $exception);
        }
    }

    private function hostAgentUnavailable(string $source, Throwable $exception): JsonResponse
    {
        Log::warning('Control Center host telemetry is unavailable.', [
            'source' => $source,
            'exception' => $exception::class,
        ]);

        return response()->json([
            'success' => false,
            'error' => 'Телеметрия хоста временно недоступна.',
            'source' => 'host-agent',
        ], 503);
    }

    /**
     * Get system settings
     */
    public function getSettings(): JsonResponse
    {
        $refresh = DB::table('settings')->where('key', 'panel.refresh_seconds')->value('value');

        return response()->json([
            'success' => true,
            'data' => $refresh === null ? [] : ['panel.refresh_seconds' => json_decode($refresh, true)],
        ]);
    }

    /**
     * Update system settings
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'key' => ['required', 'string', 'in:panel.refresh_seconds'],
            'value' => ['required', 'json'],
        ]);
        if ($request->user()?->role !== 'admin') {
            return response()->json(['success' => false, 'error' => 'Требуются права администратора.'], 403);
        }

        $decoded = json_decode($validated['value'], true);
        if (! is_int($decoded) || ! in_array($decoded, [5, 10, 15, 30], true)) {
            throw ValidationException::withMessages([
                'value' => 'Интервал должен быть одним из разрешённых значений: 5, 10, 15 или 30 секунд.',
            ]);
        }

        $exists = DB::table('settings')->where('key', $validated['key'])->exists();
        if ($exists) {
            DB::table('settings')->where('key', $validated['key'])->update([
                'value' => $validated['value'], 'updated_at' => now(),
            ]);
        } else {
            DB::table('settings')->insert([
                'key' => $validated['key'], 'value' => $validated['value'],
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Settings updated',
        ]);
    }
}
