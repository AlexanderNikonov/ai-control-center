<?php

use App\Http\Controllers\AlertController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ChartSeriesPreferenceController;
use App\Http\Controllers\CollectorSettingsController;
use App\Http\Controllers\DashboardPreferenceController;
use App\Http\Controllers\DatabaseStorageController;
use App\Http\Controllers\EnergyController;
use App\Http\Controllers\GpuController;
use App\Http\Controllers\GpuFilterPreferenceController;
use App\Http\Controllers\GpuLabelController;
use App\Http\Controllers\JournalEventController;
use App\Http\Controllers\LlmRequestController;
use App\Http\Controllers\LlmRequestFilterPreferenceController;
use App\Http\Controllers\ModelTelemetryController;
use App\Http\Controllers\RefreshIntervalPreferenceController;
use App\Http\Controllers\SystemController;
use App\Http\Controllers\TableColumnPreferenceController;
use App\Http\Controllers\TelemetryController;
use App\Http\Controllers\TelemetryExportController;
use App\Http\Controllers\TelemetryPeriodPreferenceController;
use App\Http\Controllers\UiPreferenceController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
Route::get('/health', function () {
    try {
        DB::table('migrations')->limit(1)->value('id');

        return response()->json(['status' => 'healthy']);
    } catch (Throwable) {
        return response()->json(['status' => 'unavailable', 'source' => 'database'], 503);
    }
})->middleware('throttle:60,1');

Route::middleware(['auth:sanctum', 'throttle:telemetry-read'])->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::get('/info', [SystemController::class, 'info']);
    Route::get('/system/metrics', [SystemController::class, 'metrics']);
    Route::get('/system/metrics/latest', [SystemController::class, 'latestMetrics']);
    Route::get('/system/metrics/history', [SystemController::class, 'historyMetrics']);
    Route::get('/gpu/metrics', [GpuController::class, 'metrics']);
    Route::get('/gpu/labels', [GpuLabelController::class, 'index']);
    Route::put('/gpu/labels/{uuid}', [GpuLabelController::class, 'update'])->where('uuid', '[A-Za-z0-9._:-]+')->middleware('throttle:30,1');
    Route::get('/preferences/gpu-filters', [GpuFilterPreferenceController::class, 'show']);
    Route::put('/preferences/gpu-filters', [GpuFilterPreferenceController::class, 'update'])->middleware('throttle:30,1');
    Route::get('/preferences/dashboard', [DashboardPreferenceController::class, 'index']);
    Route::put('/preferences/dashboard', [DashboardPreferenceController::class, 'update'])->middleware('throttle:30,1');
    Route::get('/preferences/chart-series', [ChartSeriesPreferenceController::class, 'index']);
    Route::put('/preferences/chart-series', [ChartSeriesPreferenceController::class, 'update'])->middleware('throttle:60,1');
    Route::get('/preferences/telemetry-period', [TelemetryPeriodPreferenceController::class, 'show']);
    Route::put('/preferences/telemetry-period', [TelemetryPeriodPreferenceController::class, 'update'])->middleware('throttle:30,1');
    Route::get('/preferences/appearance', [UiPreferenceController::class, 'show']);
    Route::put('/preferences/appearance', [UiPreferenceController::class, 'update'])->middleware('throttle:30,1');
    Route::get('/preferences/timezone', [UiPreferenceController::class, 'showTimezone']);
    Route::put('/preferences/timezone', [UiPreferenceController::class, 'updateTimezone'])->middleware('throttle:30,1');
    Route::get('/preferences/refresh-interval', [RefreshIntervalPreferenceController::class, 'show']);
    Route::put('/preferences/refresh-interval', [RefreshIntervalPreferenceController::class, 'update'])->middleware('throttle:30,1');
    Route::get('/preferences/table-columns', [TableColumnPreferenceController::class, 'show']);
    Route::put('/preferences/table-columns', [TableColumnPreferenceController::class, 'update'])->middleware('throttle:30,1');
    Route::get('/preferences/llm-request-filters', [LlmRequestFilterPreferenceController::class, 'show']);
    Route::put('/preferences/llm-request-filters', [LlmRequestFilterPreferenceController::class, 'update'])->middleware('throttle:30,1');
    Route::get('/gpu/metrics/latest', [GpuController::class, 'latestMetrics']);
    Route::get('/gpu/metrics/history', [GpuController::class, 'historyMetrics']);
    Route::get('/telemetry/status', [TelemetryController::class, 'status']);
    Route::get('/telemetry/export', TelemetryExportController::class)->middleware('throttle:telemetry-history-export');
    Route::get('/telemetry/latest', [TelemetryController::class, 'latest']);
    Route::get('/telemetry/snapshot', [TelemetryController::class, 'snapshotAt'])->middleware('throttle:30,1');
    Route::get('/telemetry/system/history', [TelemetryController::class, 'systemHistory']);
    Route::get('/telemetry/cpu-cores/history', [TelemetryController::class, 'cpuCoreHistory']);
    Route::get('/telemetry/network/history', [TelemetryController::class, 'networkHistory']);
    Route::get('/telemetry/disks/history', [TelemetryController::class, 'diskHistory']);
    Route::get('/telemetry/filesystems/latest', [TelemetryController::class, 'filesystemsLatest']);
    Route::get('/telemetry/filesystems/history', [TelemetryController::class, 'filesystemHistory']);
    Route::get('/telemetry/directories/history', [TelemetryController::class, 'directorySizesHistory']);
    Route::get('/telemetry/services/history', [TelemetryController::class, 'servicesHistory']);
    Route::get('/telemetry/services/transitions', [TelemetryController::class, 'serviceTransitions']);
    Route::get('/telemetry/services/{unit}/history', [TelemetryController::class, 'serviceHistory']);
    Route::get('/telemetry/containers/latest', [TelemetryController::class, 'containersLatest']);
    Route::get('/telemetry/containers/history', [TelemetryController::class, 'containersHistory']);
    Route::get('/telemetry/containers/transitions', [TelemetryController::class, 'containerTransitions']);
    Route::get('/telemetry/journal/events/export', [JournalEventController::class, 'export'])->middleware('throttle:journal-event-export');
    Route::get('/telemetry/journal/events', [JournalEventController::class, 'index']);
    Route::get('/llm/requests/export', [LlmRequestController::class, 'export'])->middleware('throttle:llm-request-export');
    Route::get('/llm/requests', [LlmRequestController::class, 'index']);
    Route::get('/alerts', [AlertController::class, 'index']);
    Route::get('/admin/storage', [DatabaseStorageController::class, 'show']);
    Route::put('/admin/storage/retention', [DatabaseStorageController::class, 'updateRetention'])->middleware('throttle:admin-retention');
    Route::get('/admin/collector-settings', [CollectorSettingsController::class, 'show']);
    Route::put('/admin/collector-settings', [CollectorSettingsController::class, 'update'])->middleware('throttle:10,1');
    Route::put('/alerts/rules/{ruleKey}', [AlertController::class, 'updateRule'])->where('ruleKey', '[a-z0-9_]+')->middleware('throttle:30,1');
    Route::post('/alerts/incidents/{incidentId}/acknowledge', [AlertController::class, 'acknowledge'])->whereNumber('incidentId')->middleware('throttle:30,1');
    Route::get('/telemetry/energy/history', [EnergyController::class, 'history']);
    Route::get('/telemetry/energy/settings', [EnergyController::class, 'settings']);
    Route::put('/telemetry/energy/settings', [EnergyController::class, 'updateSettings'])->middleware('throttle:10,1');
    Route::get('/telemetry/gpus/history', [TelemetryController::class, 'allGpuHistory']);
    Route::get('/telemetry/gpus/{uuid}/history', [TelemetryController::class, 'gpuHistory']);
    Route::get('/telemetry/gpus/{uuid}/processes', [TelemetryController::class, 'gpuProcesses']);
    Route::get('/telemetry/gpu-processes/{lifecycleId}/history', [TelemetryController::class, 'gpuProcessHistory'])->whereNumber('lifecycleId');
    Route::get('/models', [ModelTelemetryController::class, 'index']);
    Route::get('/models/{modelId}/history', [ModelTelemetryController::class, 'history'])->where('modelId', '[A-Za-z0-9._:-]+');
    Route::get('/models/{modelId}/events', [ModelTelemetryController::class, 'events'])->where('modelId', '[A-Za-z0-9._:-]+');

    // Docker control remains intentionally unavailable; host telemetry uses a read-only socket agent.
    $dockerUnavailable = static fn () => response()->json([
        'success' => false,
        'error' => 'Управление Docker из веб-панели отключено: Docker socket не предоставляется приложению.',
        'source' => 'docker-socket-disabled',
    ], 503);
    Route::get('/gpu/info', [GpuController::class, 'gpuInfo']);
    Route::get('/services', [SystemController::class, 'services']);
    Route::get('/docker/stats', $dockerUnavailable);
    Route::get('/docker/containers/{id?}', $dockerUnavailable);
    Route::post('/services/{name}/{action}', $dockerUnavailable);
    Route::post('/docker/containers/{id}/{action}', $dockerUnavailable);
    Route::delete('/docker/containers/{id}', $dockerUnavailable);

    // Settings
    Route::get('/settings', [SystemController::class, 'getSettings']);
    Route::post('/settings', [SystemController::class, 'updateSettings'])->middleware('throttle:10,1');

});
