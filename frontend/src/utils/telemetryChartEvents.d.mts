export interface TelemetryEventMarker {
  at: string;
  label: string;
  color: string;
}
export function selectTelemetryChartEvents(
  events: Array<{ occurred_at: string; event_code: string; severity: string }>,
  from: Date,
  to: Date,
  limit?: number,
): TelemetryEventMarker[];
