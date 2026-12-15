export interface BlockIoMetric {
  field: string;
  label: string;
  color: string;
  transform: (value: number) => number;
}

export interface BlockIoSeries {
  name: string;
  color: string;
  values: Array<[string, number | null]>;
}

export function blockIoRateSeries(
  rows: Array<Record<string, string | number | null | undefined>>,
  metrics: BlockIoMetric[],
  expectedIntervalSeconds?: number,
): BlockIoSeries[];
