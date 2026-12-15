type TelemetryChartSeries = { name: string; color: string; values: Array<[string, number | null]> };
type TelemetryChartEvent = { at: string; label: string; color: string };

export function normalizeTelemetryChartData(
  series: TelemetryChartSeries[],
  events?: TelemetryChartEvent[],
): { series: TelemetryChartSeries[]; events: TelemetryChartEvent[]; invalidPointCount: number; invalidEventCount: number };
