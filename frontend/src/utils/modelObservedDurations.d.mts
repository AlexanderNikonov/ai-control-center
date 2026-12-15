export interface ModelObservedDurations {
  coveredSeconds: number;
  stateSeconds: Record<'loaded' | 'loading' | 'queued' | 'unloading' | 'unloaded' | 'load_error' | 'unknown', number>;
  loadedSeconds: number;
  servingSeconds: number;
  idleSeconds: number;
  workloadCoverageSeconds: number;
  workloadAvailable: boolean;
  coveragePercent: number;
}

export function modelObservedDurations(
  samples: Array<Record<string, unknown>>,
  fromMs: number,
  toMs: number,
  aggregation?: 'raw' | 'rollup',
  /** Source cadence for raw model snapshots (15 s in the current collector). */
  intervalSeconds?: number,
): ModelObservedDurations;
