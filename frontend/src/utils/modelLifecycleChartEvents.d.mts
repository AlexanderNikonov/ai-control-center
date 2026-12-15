import type { TelemetryChartEvent } from '@/components/TelemetryLineChart.vue';

export function selectModelLifecycleChartEvents(
  events: Array<{ observed_at: string; to_status: string }>,
  from: Date,
  to: Date,
  limit?: number,
): TelemetryChartEvent[];
