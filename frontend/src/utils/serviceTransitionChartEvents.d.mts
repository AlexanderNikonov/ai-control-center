import type { TelemetryChartEvent } from '@/components/TelemetryLineChart.vue';

export function selectServiceTransitionChartEvents(
  events: Array<{ observed_at: string; kind: 'state_change' | 'restart_count_increase'; unit: string }>,
  from: Date,
  to: Date,
  limit?: number,
): TelemetryChartEvent[];
