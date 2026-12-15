export interface GpuPstateBucket {
  sampledAt: string;
  total: number;
  states: Array<{ name: string; count: number; percent: number }>;
}

export function buildGpuPstateHistory(rows: Array<{
  sampled_at: string;
  pstate?: string | null;
  pstate_observations?: Record<string, number | string | null>;
  pstate_observation_count?: number | string | null;
}>): GpuPstateBucket[];
