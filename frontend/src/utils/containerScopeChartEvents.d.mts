import type { TelemetryChartEvent } from '@/components/TelemetryLineChart.vue';

export function selectContainerScopeChartEvents(
  events: Array<{ observed_at: string; event_type: 'appeared_in_cgroup' | 'no_longer_observed' | 'scope_population_changed'; container_id: string }>,
  from: Date,
  to: Date,
  limit?: number,
): TelemetryChartEvent[];
