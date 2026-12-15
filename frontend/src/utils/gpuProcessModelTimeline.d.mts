export interface GpuProcessModelSample {
  sampled_at: string;
  model_id?: string | null;
}

export interface GpuProcessModelInterval {
  model_id: string | null;
  first_at: string;
  last_at: string;
  samples: number;
}

export function buildGpuProcessModelTimeline(
  samples: GpuProcessModelSample[],
  maxGapSeconds?: number,
): GpuProcessModelInterval[];
