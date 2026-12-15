export interface RequestLatencyBucket {
  bucket_at: string;
  sample_count: number;
  error_count: number;
  first_output_avg_ms: number | null;
  duration_avg_ms: number | null;
}

export interface RequestLatencySeries {
  name: string;
  color: string;
  values: Array<[string, number | null]>;
}

export function makeRequestLatencySeries(buckets?: RequestLatencyBucket[]): RequestLatencySeries[];
export function makeRequestVolumeSeries(buckets?: RequestLatencyBucket[]): RequestLatencySeries[];
