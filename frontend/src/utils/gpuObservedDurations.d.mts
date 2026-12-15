export interface GpuObservedDurations {
  utilizationObservedSeconds: number;
  activeSeconds: number;
  idleSeconds: number;
  temperatureObservedSeconds: number;
  warningSeconds: number | null;
  criticalSeconds: number | null;
  measuredIntervals: number;
  excludedGapIntervals: number;
}

export function summarizeGpuObservedDurations(
  samples: Array<{ sampled_at: string; gpu_utilization_percent?: number | string | null; temperature_c?: number | string | null }>,
  expectedIntervalSeconds: number,
  thresholds?: { warning?: number | string | null; critical?: number | string | null },
): GpuObservedDurations;
