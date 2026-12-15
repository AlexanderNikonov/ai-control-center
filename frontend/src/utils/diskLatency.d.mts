export interface DiskLatencyPoint {
  device_name?: string | null;
  sampled_at: string;
  read_operations_total?: number | string | null;
  read_time_ms_total?: number | string | null;
  write_operations_total?: number | string | null;
  write_time_ms_total?: number | string | null;
  [metric: string]: string | number | null | undefined;
}

export interface DiskLatencySeries {
  name: string;
  color: string;
  values: Array<[string, number | null]>;
}

export function diskLatencySeries(rows: DiskLatencyPoint[], expectedIntervalSeconds?: number, maxGapSeconds?: number): DiskLatencySeries[];
