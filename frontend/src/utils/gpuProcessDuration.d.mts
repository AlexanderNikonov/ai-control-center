export function observedGpuProcessDurationSeconds(process: {
  first_seen_at?: string | null;
  last_seen_at?: string | null;
  ended_observed_at?: string | null;
} | null | undefined): number | null;
