<?php

return [
    'model_sample_interval_seconds' => (int) env('TELEMETRY_MODELS_INTERVAL_SECONDS', 5),
    'directory_size_interval_seconds' => (int) env('TELEMETRY_DIRECTORY_SIZE_INTERVAL_SECONDS', 43200),
    'disk_floor_bytes' => (int) env('TELEMETRY_DISK_FLOOR_BYTES', 32_212_254_720),
    'disk_warning_bytes' => (int) env('TELEMETRY_DISK_WARNING_BYTES', 37_580_953_600),
    'rollup_max_hours_per_run' => (int) env('TELEMETRY_ROLLUP_MAX_HOURS_PER_RUN', 1),
    'delete_batch_rows' => (int) env('TELEMETRY_RETENTION_BATCH_ROWS', 1000),
    'raw_retention_days' => (int) env('TELEMETRY_RAW_RETENTION_DAYS', 7),
    'rollup_retention_days' => [
        60 => (int) env('TELEMETRY_MINUTE_RETENTION_DAYS', 90),
        900 => (int) env('TELEMETRY_15M_RETENTION_DAYS', 365),
        3600 => (int) env('TELEMETRY_HOURLY_RETENTION_DAYS', 1825),
        86400 => (int) env('TELEMETRY_DAILY_RETENTION_DAYS', 3650),
    ],
    'process_lifecycle_retention_days' => (int) env('TELEMETRY_PROCESS_RETENTION_DAYS', 365),
    'model_sample_retention_days' => (int) env('TELEMETRY_MODEL_SAMPLE_RETENTION_DAYS', 7),
    'model_event_retention_days' => (int) env('TELEMETRY_MODEL_EVENT_RETENTION_DAYS', 365),
    'journal_event_retention_days' => (int) env('TELEMETRY_JOURNAL_EVENT_RETENTION_DAYS', 365),
    'request_retention_days' => (int) env('TELEMETRY_REQUEST_RETENTION_DAYS', 365),
    'incident_retention_days' => (int) env('TELEMETRY_ALERT_RETENTION_DAYS', 365),
    'storage_sample_retention_days' => (int) env('TELEMETRY_STORAGE_SAMPLE_RETENTION_DAYS', 400),
    'journal_units' => [
        'ai-llama-server.service', 'ai-gpu-resource-gate.service', 'ai-gpu-health-monitor.service',
        'ai-comfyui.service', 'ai-vision-api.service', 'docker.service',
        'ai-control-center-host-agent.service',
        'kernel',
        'docker:ai-control-center-web-1', 'docker:ai-control-center-backend-1',
        'docker:ai-control-center-worker-1', 'docker:ai-control-center-scheduler-1',
        'docker:ai-control-center-telemetry-collector-1', 'docker:ai-control-center-redis-1',
        'docker:ai-control-center-mariadb-1', 'docker:open-webui', 'docker:searxng',
    ],
];
