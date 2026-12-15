export interface NetworkCounterMetric {
  field: string;
  label: string;
  color: string;
}

export interface NetworkCounterPoint {
  sampled_at: string;
  interface_name?: string | null;
  [key: string]: unknown;
}

export interface NetworkCounterSeries {
  name: string;
  color: string;
  values: Array<[string, number | null]>;
}

export function networkCounterDeltaSeries(
  rows: NetworkCounterPoint[],
  metrics: NetworkCounterMetric[],
): NetworkCounterSeries[];
