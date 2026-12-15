import axios from 'axios';
import type { AxiosInstance } from 'axios';

// Конфигурация API
const API_BASE_URL = (import.meta as any).env.VITE_API_BASE_URL || '/api';

// Создание экземпляра axios
const api: AxiosInstance = axios.create({
  baseURL: API_BASE_URL,
  headers: {
    'Content-Type': 'application/json',
  },
});

// Интерфейсы для типизации данных
export interface SystemMetric {
  id: number;
  cpu_usage: number;
  memory_used: number;
  memory_total: number;
  disk_used: number;
  disk_total: number;
  network_rx: number;
  network_tx: number;
  load_1: number;
  load_5: number;
  load_15: number;
  created_at: string;
}

export interface GpuMetric {
  id: number;
  gpu_index: number;
  gpu_name: string;
  gpu_uuid: string;
  pci_bus_id: string;
  driver_version: string;
  compute_capability: string;
  temperature: number;
  power_usage: number;
  power_limit: number;
  memory_total: number;
  memory_used: number;
  memory_free: number;
  gpu_utilization: number;
  pstate: string;
  fan_speed: number;
  pcie_link?: string;
  created_at: string;
}

export interface Container {
  id: string;
  name: string;
  image: string;
  status: string;
  ports?: string;
  running_for: string;
  cpu_percent?: number;
  memory_usage?: number;
}

export interface Service {
  id: number;
  unit: string;
  name: string;
  description: string;
  status: string;
  is_enabled: boolean;
  substate?: string;
  load_state?: string;
  restart_count?: number;
  main_pid?: number | null;
  memory_current_bytes?: number | null;
  cpu_usage_nsec?: number | null;
  active_since?: string | null;
}

export interface JournalEvent {
  occurred_at: string;
  observed_at: string;
  source_unit: string;
  priority: number;
  severity: 'warning' | 'error' | 'critical';
  event_code: string;
  message: string;
  message_id: string | null;
  errno: number | null;
}

export interface AlertRule {
  id: number;
  key: string;
  name: string;
  description: string;
  metric_key: string;
  comparator: string;
  warning_threshold: number | null;
  critical_threshold: number | null;
  hysteresis: number;
  hold_seconds: number;
  recovery_seconds: number;
  enabled: boolean;
  supported: boolean;
  unsupported_reason: string | null;
}

export interface AlertIncident {
  id: number;
  fingerprint: string;
  entity_key: string;
  severity: 'info' | 'warning' | 'critical';
  status: 'active' | 'recovered';
  observed_value: number | null;
  threshold_value: number | null;
  source_state: string | null;
  first_seen_at: string;
  last_seen_at: string;
  recovered_at: string | null;
  acknowledged_at: string | null;
  acknowledgement_comment: string | null;
  acknowledged_by_name: string | null;
  rule_key: string;
  rule_name: string;
  metric_key: string;
}

export interface ContainerCgroupSnapshot {
  container_id: string;
  sampled_at: string;
  scope_populated: boolean | number | null;
  docker_metadata_available: boolean | number | null;
  docker_name: string | null;
  docker_image: string | null;
  docker_state: string | null;
  docker_health: string | null;
  docker_restart_count: number | string | null;
  docker_started_at: string | null;
  memory_current_bytes: number | string | null;
  memory_limit_bytes: number | string | null;
  cpu_usage_usec: number | string | null;
  cpu_throttled_usec: number | string | null;
  pids_current: number | string | null;
  pids_limit: number | string | null;
  io_read_bytes_total: number | string | null;
  io_written_bytes_total: number | string | null;
  io_read_operations_total: number | string | null;
  io_write_operations_total: number | string | null;
  network_rx_bytes_total: number | string | null;
  network_tx_bytes_total: number | string | null;
  network_rx_packets_total: number | string | null;
  network_tx_packets_total: number | string | null;
  network_rx_errors_total: number | string | null;
  network_tx_errors_total: number | string | null;
  network_rx_dropped_total: number | string | null;
  network_tx_dropped_total: number | string | null;
}

export interface LiveEnvelope<T> {
  success: boolean;
  data: T;
  source?: string;
  updated_at?: string;
  error?: string;
}

export interface User {
  id: number;
  name: string;
  email: string;
  role: string;
}

export interface GpuViewFilters {
  search: string;
  activity: 'all' | 'active' | 'idle';
  sort: 'index' | 'utilization' | 'temperature' | 'memory' | 'power';
  view: 'cards' | 'table';
  selected_uuids: string[];
  compare_open: boolean;
  heatmap_metric: 'utilization' | 'temperature' | 'memory';
  heatmap_period: string;
}

export interface LoginRequest {
  email: string;
  password: string;
}

export interface LoginResponse {
  token: string;
  user: User;
}

export interface TelemetryHistoryPoint {
  id: number;
  sampled_at: string;
  sample_count?: number;
  bucket_seconds?: number;
  [metric: string]: string | number | null | undefined;
}

export interface HistoricalSnapshotEntry<T extends Record<string, unknown>> {
  availability: 'available' | 'stale' | 'no_prior_sample';
  sampled_at: string | null;
  age_seconds: number | null;
  max_age_seconds: number;
  data: T | null;
}

export interface HistoricalTelemetrySnapshot {
  server: { hostname: string | null };
  selected_at: string;
  system: HistoricalSnapshotEntry<Record<string, unknown>>;
  gpus: Array<{ gpu_uuid: string; gpu_index: number; name: string | null } & HistoricalSnapshotEntry<Record<string, unknown>>>;
  models: Array<{ model_id: string; display_name: string } & HistoricalSnapshotEntry<Record<string, unknown>>>;
  active_requests: Array<{ request_id: string; model_id: string | null; endpoint: string; client_source: string; client_source_basis: string; status: string; started_at: string; queue_wait_ms: number | null }>;
}

export interface TelemetryEnvelope<T> {
  success: boolean;
  data: T;
  availability?: string;
  meta?: { server_id?: string; from_utc?: string; to_utc?: string; sampled_at?: string | null; count?: number; has_more?: boolean; next_cursor?: number | null; truncated?: boolean; resolution_seconds?: number; aggregation?: 'raw' | 'rollup'; displayed_from_utc?: string | null; displayed_to_utc?: string | null; counter_note?: string; source?: string };
}

export interface TelemetryStatusData {
  collector: {
    status: string;
    last_attempt_at: string | null;
    last_success_at: string | null;
    last_error_code: string | null;
    consecutive_errors: number;
    queued_snapshots: number;
    queued_bytes: number;
    dropped_samples: number;
    persisted_snapshots: number;
    heartbeat_age_seconds: number | null;
  } | null;
  server: { id: string; hostname: string; last_seen_at?: string | null } | null;
  latest_samples: {
    system: string | null;
    gpu: string | null;
    processes: string | null;
    services: string | null;
  } | null;
}

export interface EnergyReport {
  summary: {
    gpu_energy_wh: number | null;
    gpu_energy_kwh: number | null;
    measured_coverage_seconds: number;
    uncovered_seconds: number;
    coverage_percent: number | null;
    sample_count: number;
    average_measured_gpu_power_watts: number | null;
    llm_request_energy_wh: number | null;
    outside_attributed_llm_energy_wh: number | null;
    llm_activity_coverage_gpu_seconds: number | null;
    measured_output_tokens: number | null;
    output_tokens_per_llm_gpu_wh: number | null;
  } | null;
  gpus: Array<{
    gpu_uuid: string;
    gpu_index: number;
    gpu_name: string;
    energy_wh: number | null;
    coverage_seconds: number;
    gap_seconds: number;
    sample_count: number;
    average_measured_power_watts: number | null;
    llm_request_energy_wh: number | null;
    outside_attributed_llm_energy_wh: number | null;
    llm_activity_coverage_seconds: number | null;
  }>;
  series: Array<{
    sampled_at: string;
    energy_wh: number | null;
    coverage_seconds: number;
    llm_request_energy_wh: number | null;
    outside_attributed_llm_energy_wh: number | null;
    llm_activity_coverage_seconds: number | null;
    [gpuUuid: string]: string | number | null;
  }>;
}

export interface FilesystemSnapshot {
  mount_point: string;
  mount_points?: string[];
  device_name: string | null;
  filesystem_type: string | null;
  sampled_at: string;
  total_bytes: number | string | null;
  used_bytes: number | string | null;
  available_bytes: number | string | null;
  reserved_bytes: number | string | null;
  usage_percent: number | string | null;
  inodes_total: number | string | null;
  inodes_used: number | string | null;
  inodes_available: number | string | null;
}

export interface DirectorySizeSample {
  id: number;
  scope: 'model_store' | 'system_journal';
  sampled_at: string;
  size_bytes: number | string | null;
  availability: 'available' | 'unavailable';
  reason_code: 'source_unavailable' | 'scan_timeout' | 'measurement_unavailable' | null;
}

export interface DatabaseRetentionPolicy {
  raw_days: number;
  model_sample_days: number;
  process_days: number;
  model_event_days: number;
  journal_days: number;
  request_days: number;
  incident_days: number;
  storage_sample_days: number;
  rollup_days: Record<string, number>;
}

export interface DatabaseStorageReport {
  schema: string | null;
  totals: { data_bytes: number; index_bytes: number; estimated_rows: number; table_count: number } | null;
  tables: Array<{ name: string; estimated_rows: number; data_bytes: number; index_bytes: number; total_bytes: number }>;
  sample?: { sampled_at: string; age_seconds: number; data_bytes: number; index_bytes: number; estimated_rows: number; table_count: number } | null;
  history: Array<{ sampled_at: string; data_bytes: number; index_bytes: number; total_bytes: number; estimated_rows: number; ai_disk_free_bytes: number | null }>;
  oldest_telemetry_at?: string | null;
  newest_telemetry_at?: string | null;
  growth_bytes_per_day?: number | null;
  disk_consumption_bytes_per_day?: number | null;
  disk_forecast_from?: string | null;
  disk_forecast_to?: string | null;
  disk_free_bytes?: number | null;
  disk_reserve_bytes?: number | null;
  days_until_reserve?: number | null;
  row_estimate_note?: string;
  retention: DatabaseRetentionPolicy;
}

export interface GpuProcessLifecycle {
  id: number;
  process_key: string;
  gpu_uuid: string;
  pid: number;
  identity_confident: boolean;
  process_name: string;
  service_unit: string | null;
  container_id: string | null;
  model_id: string | null;
  workload_type: string;
  process_started_at: string | null;
  first_seen_at: string;
  last_seen_at: string;
  ended_observed_at: string | null;
  peak_vram_bytes: number | string | null;
  last_model_id?: string | null;
  last_gpu_sampled_at?: string | null;
  last_used_vram_bytes?: number | string | null;
  last_gpu_utilization_percent?: number | string | null;
}

export interface ContainerScopeTransition {
  container_id: string;
  event_type: 'appeared_in_cgroup' | 'no_longer_observed' | 'scope_population_changed';
  previous_sampled_at: string;
  observed_at: string;
  sample_gap_seconds: number;
  previous_scope_populated: number | string | null;
  scope_populated: number | string | null;
}

export interface ModelTelemetry {
  model_id: string;
  display_name: string;
  status: string;
  source_state: string | null;
  model_path: string | null;
  context_configured: number | string | null;
  context_length_catalog: number | string | null;
  native_context: number | string | null;
  parameter_count: number | string | null;
  model_size_bytes: number | string | null;
  quantization: string | null;
  catalog_metadata: Record<string, unknown>;
  max_output_configured: number | string | null;
  batch_size: number | string | null;
  ubatch_size: number | string | null;
  parallel_slots: number | string | null;
  configuration: Record<string, unknown>;
  first_seen_at: string;
  last_seen_at: string;
  sampled_at: string | null;
  sample_age_seconds: number | null;
  latest_lifecycle_event_type?: string | null;
  latest_lifecycle_from_status?: string | null;
  latest_lifecycle_to_status?: string | null;
  latest_lifecycle_observed_at?: string | null;
  active_slots: number | string | null;
  context_per_slot: number | string | null;
  active_prompt_tokens: number | string | null;
  active_prompt_tokens_processed: number | string | null;
  active_prompt_tokens_cached: number | string | null;
  active_decode_tokens: number | string | null;
  active_output_budget_tokens: number | string | null;
  prompt_tokens_total: number | string | null;
  prompt_tokens_cached_total: number | string | null;
  decode_tokens_total: number | string | null;
  requests_processing: number | string | null;
  requests_deferred: number | string | null;
  prompt_seconds_total: number | string | null;
  decode_seconds_total: number | string | null;
}

export interface ModelRuntimeSample {
  sampled_at: string;
  status: string;
  sample_count?: number;
  bucket_seconds?: number;
  status_observations?: Record<string, number>;
  status_observation_count?: number;
  active_slots: number | string | null;
  context_per_slot: number | string | null;
  active_prompt_tokens: number | string | null;
  active_prompt_tokens_processed: number | string | null;
  active_prompt_tokens_cached: number | string | null;
  active_decode_tokens: number | string | null;
  active_output_budget_tokens: number | string | null;
  prompt_tokens_total: number | string | null;
  prompt_tokens_cached_total: number | string | null;
  decode_tokens_total: number | string | null;
  requests_processing: number | string | null;
  requests_deferred: number | string | null;
  prompt_seconds_total: number | string | null;
  decode_seconds_total: number | string | null;
}

export interface LlmRequestHistoryItem {
  request_id: string;
  model_id: string | null;
  llama_slot_id: number | null;
  slot_assignment_basis: 'model_profile_parallel_1' | 'vision_service_parallel_1' | null;
  endpoint: 'chat_completions' | 'responses' | 'completions' | 'embeddings';
  client_source: 'unknown' | 'opencode' | 'codex' | 'open_webui';
  client_source_basis: 'unknown' | 'reported_user_agent';
  status: 'in_progress' | 'completed' | 'error' | 'cancelled';
  started_at: string;
  finished_at: string | null;
  http_status: number | null;
  backend_first_output_ms: number | null;
  gateway_first_output_ms: number | null;
  queue_wait_ms: number | null;
  duration_ms: number | null;
  prompt_tokens: number | null;
  completion_tokens: number | null;
  reasoning_tokens: number | null;
  cached_prompt_tokens: number | null;
  decode_window_ms: number | null;
  token_usage_source: 'upstream_sse' | null;
  error_code: string | null;
}

export interface DashboardPreferences {
  order: string[];
  visible: string[];
  layout: 'balanced' | 'wide';
}

export interface LlmRequestHistoryResponse {
  success: boolean;
  data: LlmRequestHistoryItem[];
  meta: {
    from_utc: string;
    to_utc: string;
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    summary: {
      request_count: number;
      in_progress_count: number;
      error_count: number;
      avg_first_output_ms: number | null;
      avg_gateway_first_output_ms: number | null;
      gateway_first_output_count: number;
      avg_queue_wait_ms: number | null;
      queue_timed_request_count: number;
      avg_duration_ms: number | null;
      timed_request_count: number;
      token_usage: {
        measured_request_count: number;
        prompt_tokens_request_count: number;
        prompt_tokens_total: number | null;
        completion_tokens_request_count: number;
        completion_tokens_total: number | null;
        reasoning_tokens_request_count: number;
        reasoning_tokens_total: number | null;
        cached_prompt_tokens_request_count: number;
        cached_prompt_tokens_total: number | null;
        source: 'upstream_sse';
      };
      status_counts: Record<string, number>;
      timing_scope: string;
    };
    client_attribution: string;
    client_sources: Array<{
      source: LlmRequestHistoryItem['client_source']; basis: LlmRequestHistoryItem['client_source_basis'];
      request_count: number; error_count: number; avg_duration_ms: number | null; timed_request_count: number;
      token_usage_request_count: number; prompt_tokens_request_count: number; prompt_tokens_total: number | null;
      completion_tokens_request_count: number; completion_tokens_total: number | null;
    }>;
    payloads_stored: false;
    timing_scope: string;
    latency_resolution_seconds: number;
    latency_history: LlmRequestLatencyBucket[];
    token_usage_history: LlmRequestTokenUsageBucket[];
  };
}

export interface LlmRequestLatencyBucket {
  bucket_at: string;
  sample_count: number;
  error_count: number;
  first_output_count: number;
  first_output_avg_ms: number | null;
  first_output_min_ms: number | null;
  first_output_max_ms: number | null;
  gateway_first_output_count: number;
  gateway_first_output_avg_ms: number | null;
  gateway_first_output_min_ms: number | null;
  gateway_first_output_max_ms: number | null;
  queue_wait_count: number;
  queue_wait_avg_ms: number | null;
  queue_wait_min_ms: number | null;
  queue_wait_max_ms: number | null;
  duration_count: number;
  duration_avg_ms: number | null;
  duration_min_ms: number | null;
  duration_max_ms: number | null;
}

export interface LlmRequestTokenUsageBucket {
  bucket_at: string;
  sample_count: number;
  prompt_token_request_count: number;
  prompt_tokens: number | null;
  completion_token_request_count: number;
  completion_tokens: number | null;
  cached_prompt_token_request_count: number;
  cached_prompt_tokens: number | null;
}

// Request interceptor for adding auth token
api.interceptors.request.use(
  (config) => {
    const token = localStorage.getItem('auth_token');
    if (token) {
      config.headers.Authorization = `Bearer ${token}`;
    }
    return config;
  },
  (error) => {
    return Promise.reject(error);
  }
);

// Response interceptor for handling errors
api.interceptors.response.use(
  (response) => response,
  (error) => {
    if (error.response?.status === 401) {
      localStorage.removeItem('auth_token');
      window.location.href = '/login';
    }
    return Promise.reject(error);
  }
);

// API методы
export default {
  // Аутентификация
  auth: {
    login: (data: LoginRequest) => api.post<LoginResponse>('/auth/login', data),
    logout: () => api.post('/auth/logout'),
    me: () => api.get<User>('/auth/me', { timeout: 5000 }),
  },

  // Системные метрики
  system: {
    metrics: () => api.get<{ data: SystemMetric[] }>('/system/metrics'),
    latest: () => api.get<{ data: SystemMetric | null }>('/system/metrics/latest'),
    history: (hours: number = 24) => api.get<SystemMetric[]>('/system/metrics/history', { params: { hours } }),
    info: () => api.get<LiveEnvelope<any>>('/info'),
    settings: () => api.get<LiveEnvelope<Record<string, unknown>>>('/settings'),
    updateSetting: (key: string, value: unknown) => api.post('/settings', { key, value: JSON.stringify(value) }),
  },

  // GPU метрики
  gpu: {
    metrics: () => api.get<{ data: GpuMetric[] }>('/gpu/metrics'),
    latest: () => api.get<{ data: GpuMetric | null }>('/gpu/metrics/latest'),
    history: (hours: number = 24) => api.get<GpuMetric[]>('/gpu/metrics/history', { params: { hours } }),
    info: () => api.get<LiveEnvelope<GpuMetric[]>>('/gpu/info'),
    labels: () => api.get<{ success: boolean; data: { labels: Record<string, string> } }>('/gpu/labels'),
    updateLabel: (uuid: string, label: string) => api.put<{ success: boolean; data: { labels: Record<string, string> } }>(`/gpu/labels/${encodeURIComponent(uuid)}`, { label }),
  },

  dashboardPreferences: {
    get: () => api.get<{ success: boolean; data: DashboardPreferences }>('/preferences/dashboard'),
    save: (data: DashboardPreferences) => api.put<{ success: boolean; data: DashboardPreferences }>('/preferences/dashboard', data),
  },

  appearancePreferences: {
    get: () => api.get<{ success: boolean; data: { theme: 'light' | 'dark' | 'system' } }>('/preferences/appearance'),
    save: (theme: 'light' | 'dark' | 'system') => api.put<{ success: boolean; data: { theme: 'light' | 'dark' | 'system' } }>('/preferences/appearance', { theme }),
  },
  timezonePreferences: {
    get: () => api.get<{ success: boolean; data: { timezone: string } }>('/preferences/timezone'),
    save: (timezone: string) => api.put<{ success: boolean; data: { timezone: string } }>('/preferences/timezone', { timezone }),
  },
  refreshIntervalPreferences: {
    get: () => api.get<{ success: boolean; data: { refresh_seconds: number } }>('/preferences/refresh-interval'),
    save: (refreshSeconds: number) => api.put<{ success: boolean; data: { refresh_seconds: number } }>('/preferences/refresh-interval', { refresh_seconds: refreshSeconds }),
  },
  adminCollectorSettings: {
    get: () => api.get<{ success: boolean; data: { system_gpu_interval_seconds: number; minimum_seconds: number; maximum_seconds: number } }>('/admin/collector-settings'),
    save: (seconds: number) => api.put<{ success: boolean; data: { system_gpu_interval_seconds: number; minimum_seconds: number; maximum_seconds: number } }>('/admin/collector-settings', { system_gpu_interval_seconds: seconds }),
  },
  tableColumnPreferences: {
    get: (table: 'gpus' | 'requests' | 'model_compare') => api.get<{ success: boolean; data: { table: string; visible: string[] } }>('/preferences/table-columns', { params: { table } }),
    save: (table: 'gpus' | 'requests' | 'model_compare', visible: string[]) => api.put<{ success: boolean; data: { table: string; visible: string[] } }>('/preferences/table-columns', { table, visible }),
  },
  gpuFilterPreferences: {
    get: (signal?: AbortSignal) => api.get<{ success: boolean; data: GpuViewFilters }>('/preferences/gpu-filters', { signal, timeout: 5000 }),
    save: (filters: GpuViewFilters) => api.put<{ success: boolean; data: GpuViewFilters }>('/preferences/gpu-filters', filters, { timeout: 5000 }),
  },
  llmRequestFilterPreferences: {
    get: (signal?: AbortSignal) => api.get<{ success: boolean; data: { model_id: string; status: string; endpoint: string; client_source: string; request_id: string } }>('/preferences/llm-request-filters', { signal }),
    save: (filters: { model_id: string; status: string; endpoint: string; client_source: string; request_id: string }) => api.put<{ success: boolean; data: typeof filters }>('/preferences/llm-request-filters', filters, { timeout: 5000 }),
  },
  chartSeriesPreferences: {
    get: () => api.get<{ success: boolean; data: Record<string, string[]> }>('/preferences/chart-series'),
    save: (key: string, hidden: string[]) => api.put<{ success: boolean; data: { key: string; hidden: string[] } }>('/preferences/chart-series', { key, hidden }),
  },
  telemetryPeriodPreferences: {
    get: () => api.get<{ success: boolean; data: { period: string; from: string; to: string } | null }>('/preferences/telemetry-period'),
    save: (range: { period: string; from: string; to: string }) => api.put<{ success: boolean; data: { period: string; from: string; to: string } }>('/preferences/telemetry-period', range),
  },

  models: {
    list: () => api.get<LiveEnvelope<ModelTelemetry[]>>('/models'),
    history: (modelId: string, from: Date, to: Date, limit = 2000) => api.get<TelemetryEnvelope<ModelRuntimeSample[]>>(`/models/${encodeURIComponent(modelId)}/history`, { params: { from: from.toISOString(), to: to.toISOString(), limit } }),
    events: (modelId: string, from?: Date, to?: Date, limit = 100) => api.get<TelemetryEnvelope<Array<{ event_type: string; from_status: string | null; to_status: string; observed_at: string; source: string }>>>(`/models/${encodeURIComponent(modelId)}/events`, { params: { from: from?.toISOString(), to: to?.toISOString(), limit } }),
  },

  llmRequests: {
    history: (params: { from: string; to: string; page?: number; per_page?: number; model_id?: string; status?: string; endpoint?: string; client_source?: LlmRequestHistoryItem['client_source']; request_id?: string }) => api.get<LlmRequestHistoryResponse>('/llm/requests', { params }),
    exportUrl: (params: { from: string; to: string; model_id?: string; status?: string; endpoint?: string; client_source?: LlmRequestHistoryItem['client_source']; request_id?: string; format: 'csv' | 'json' }) => {
      const query = new URLSearchParams(Object.entries(params).filter((entry): entry is [string, string] => typeof entry[1] === 'string'));
      return new URL(`/api/llm/requests/export?${query.toString()}`, window.location.origin).toString();
    },
  },

  telemetry: {
    historyExportUrl: (params: { source: string; from: string; to: string; entity?: string; format: 'csv' | 'json' }) => {
      const query = new URLSearchParams(Object.entries(params).filter((entry): entry is [string, string] => typeof entry[1] === 'string'));
      return new URL(`/api/telemetry/export?${query.toString()}`, window.location.origin).toString();
    },
    status: () => api.get<TelemetryEnvelope<TelemetryStatusData>>('/telemetry/status'),
    latest: () => api.get<TelemetryEnvelope<any>>('/telemetry/latest'),
    snapshot: (at: string) => api.get<{ success: boolean; data: HistoricalTelemetrySnapshot | null; meta?: { source: string; rollups_used_as_exact_snapshot: false; active_requests_truncated: boolean; request_history_note: string } }>('/telemetry/snapshot', { params: { at } }),
    systemHistory: (from: string, to: string, limit = 1000) => api.get<TelemetryEnvelope<TelemetryHistoryPoint[]>>('/telemetry/system/history', { params: { from, to, limit } }),
    cpuCoreHistory: (from: string, to: string, limit = 1000) => api.get<TelemetryEnvelope<TelemetryHistoryPoint[]>>('/telemetry/cpu-cores/history', { params: { from, to, limit } }),
    networkHistory: (from: string, to: string, limit = 1000) => api.get<TelemetryEnvelope<TelemetryHistoryPoint[]>>('/telemetry/network/history', { params: { from, to, limit } }),
    diskHistory: (from: string, to: string, limit = 1000) => api.get<TelemetryEnvelope<TelemetryHistoryPoint[]>>('/telemetry/disks/history', { params: { from, to, limit } }),
    filesystemsLatest: () => api.get<{ success: boolean; data: FilesystemSnapshot[]; availability?: string; meta?: { sampled_at: string | null; count: number } }>('/telemetry/filesystems/latest'),
    filesystemsHistory: (from: string, to: string, limit = 1000) => api.get<TelemetryEnvelope<TelemetryHistoryPoint[]>>('/telemetry/filesystems/history', { params: { from, to, limit } }),
    directorySizesHistory: (from: string, to: string, limit = 20000) => api.get<TelemetryEnvelope<DirectorySizeSample[]>>('/telemetry/directories/history', { params: { from, to, limit } }),
    serviceHistory: (unit: string, from: string, to: string, limit = 1000) => api.get<TelemetryEnvelope<TelemetryHistoryPoint[]>>(`/telemetry/services/${encodeURIComponent(unit)}/history`, { params: { from, to, limit } }),
    servicesHistory: (from: string, to: string, limit = 1000) => api.get<TelemetryEnvelope<TelemetryHistoryPoint[]>>('/telemetry/services/history', { params: { from, to, limit } }),
    serviceTransitions: (from: string, to: string, limit = 100, unit?: string) => api.get<{ success: boolean; data: Array<{ unit: string; kind: 'state_change' | 'restart_count_increase'; from_state: string | null; to_state: string | null; from_sub_state: string | null; to_sub_state: string | null; restart_delta: number; sample_gap_seconds: number; previous_sample_at: string; observed_at: string }>; meta: { source: string; timestamps_are_observation_times: boolean; sample_window_uncertainty: string; has_more: boolean } }>('/telemetry/services/transitions', { params: { from, to, limit, unit } }),
    containersLatest: () => api.get<{ success: boolean; data: ContainerCgroupSnapshot[]; meta?: { sampled_at: string | null; count: number; docker_metadata_available: boolean; docker_metadata_count: number; docker_metadata_coverage: number | null } }>('/telemetry/containers/latest'),
    containersHistory: (from: string, to: string, limit = 1000) => api.get<TelemetryEnvelope<TelemetryHistoryPoint[]>>('/telemetry/containers/history', { params: { from, to, limit } }),
    containerTransitions: (from: string, to: string, limit = 200) => api.get<{ success: boolean; data: ContainerScopeTransition[]; meta: { from_utc: string; to_utc: string; count: number; has_more: boolean; source: string; timestamps_are_detection_intervals: boolean; scope_events_are_docker_lifecycle_proof: false; max_compared_sample_gap_seconds: number } }>('/telemetry/containers/transitions', { params: { from, to, limit } }),
    journalEvents: (params: { from?: string; to?: string; severity?: string; unit?: string; q?: string; limit?: number } = {}) => api.get<TelemetryEnvelope<JournalEvent[]>>('/telemetry/journal/events', { params }),
    journalExportUrl: (params: { from: string; to: string; severity?: string; unit?: string; q?: string; format: 'csv' | 'json' }) => {
      const query = new URLSearchParams(Object.entries(params).filter((entry): entry is [string, string] => typeof entry[1] === 'string'));
      return new URL(`/api/telemetry/journal/events/export?${query.toString()}`, window.location.origin).toString();
    },
    alerts: () => api.get<{ success: boolean; data: { server: { id: string; hostname: string } | null; rules: AlertRule[]; incidents: AlertIncident[] }; meta: { active_count: number; collector_status: string | null; last_success_at: string | null; generated_at: string; mode: 'monitoring_only'; mutations_automatic: false } }>('/alerts'),
    databaseStorage: () => api.get<{ success: boolean; availability: string; reason?: string; data: DatabaseStorageReport }>('/admin/storage'),
    updateRetentionPolicy: (data: DatabaseRetentionPolicy) => api.put<{ success: boolean; data: DatabaseRetentionPolicy }>('/admin/storage/retention', data),
    updateAlertRule: (key: string, data: Partial<Pick<AlertRule, 'warning_threshold' | 'critical_threshold' | 'hysteresis' | 'hold_seconds' | 'recovery_seconds' | 'enabled'>>) => api.put(`/alerts/rules/${encodeURIComponent(key)}`, data),
    acknowledgeAlert: (id: number, comment?: string) => api.post(`/alerts/incidents/${id}/acknowledge`, { comment }),
    gpuHistory: (from: string, to: string, limit = 1000) => api.get<TelemetryEnvelope<TelemetryHistoryPoint[]>>('/telemetry/gpus/history', { params: { from, to, limit } }),
  energyHistory: (from: string, to: string) => api.get<{ success: boolean; data: EnergyReport; meta: { from_utc: string; to_utc: string; resolution_seconds?: number; method?: string; source_interval_seconds?: number; power_scope: 'gpu_only'; data_availability?: string; activity_attribution?: string; activity_resolution_seconds?: number | null }; availability?: string }>('/telemetry/energy/history', { params: { from, to } }),
    energySettings: () => api.get<{ success: boolean; data: { tariff_per_kwh: number | null; currency: string } }>('/telemetry/energy/settings'),
    updateEnergySettings: (tariff: number, currency: string) => api.put('/telemetry/energy/settings', { tariff_per_kwh: tariff, currency }),
    oneGpuHistory: (uuid: string, from: string, to: string, limit = 1000) => api.get<TelemetryEnvelope<TelemetryHistoryPoint[]>>(`/telemetry/gpus/${encodeURIComponent(uuid)}/history`, { params: { from, to, limit } }),
    gpuProcesses: (uuid: string, state: 'active' | 'completed' | 'all' = 'all', limit = 50) => api.get<TelemetryEnvelope<GpuProcessLifecycle[]>>(`/telemetry/gpus/${encodeURIComponent(uuid)}/processes`, { params: { state, limit } }),
    gpuProcessHistory: (lifecycleId: number, from: string, to: string, limit = 2000) => api.get<TelemetryEnvelope<TelemetryHistoryPoint[]>>(`/telemetry/gpu-processes/${lifecycleId}/history`, { params: { from, to, limit } }),
  },

  // Docker
  docker: {
    containers: () => api.get<LiveEnvelope<Container[]>>('/docker/containers'),
    container: (id: string) => api.get(`/docker/containers/${id}`),
    start: (id: string) => api.post(`/docker/containers/${id}/start`),
    stop: (id: string) => api.post(`/docker/containers/${id}/stop`),
    restart: (id: string) => api.post(`/docker/containers/${id}/restart`),
    kill: (id: string) => api.post(`/docker/containers/${id}/kill`),
    remove: (id: string) => api.delete(`/docker/containers/${id}`),
    stats: () => api.get('/docker/stats'),
  },

  // Сервисы
  services: {
    list: () => api.get<LiveEnvelope<Service[]>>('/services'),
    start: (name: string) => api.post(`/services/${name}/start`),
    stop: (name: string) => api.post(`/services/${name}/stop`),
    restart: (name: string) => api.post(`/services/${name}/restart`),
    updateSettings: (settings: Record<string, any>) => api.post('/services/settings', settings),
  },
};
