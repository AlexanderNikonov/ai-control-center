export interface RequestTimelineSeries {
  gpuUtilization: Array<[string, number | null]>;
  gpuMaxTemperature: Array<[string, number | null]>;
  gpuVramPercent: Array<[string, number | null]>;
  gpuPower: Array<[string, number | null]>;
  cpuUtilization: Array<[string, number | null]>;
  memoryPercent: Array<[string, number | null]>;
  counts: { gpuBuckets: number; systemSamples: number; maxGpuCardsPerBucket: number; maxVramCardsPerBucket: number };
}

export function buildRequestTimeline(
  gpuRows: Array<Record<string, string | number | null | undefined>>,
  systemRows: Array<Record<string, string | number | null | undefined>>,
  expectedIntervalSeconds?: number,
): RequestTimelineSeries;

export function requestTimelineRange(
  request: { started_at: string; finished_at: string | null; queue_wait_ms: number | null },
  paddingSeconds?: number,
  maxWindowSeconds?: number,
): { from: string; to: string; truncated: boolean } | null;
