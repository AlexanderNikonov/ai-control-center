export interface ServiceAvailabilitySample {
  unit?: string | null;
  sampled_at?: string | null;
  active_state?: string | null;
}

export interface ServiceAvailabilityResult {
  unit: string;
  active_seconds: number;
  not_active_seconds: number;
  unknown_state_seconds: number;
  observed_seconds: number;
  missing_seconds: number;
  coverage_percent: number;
  gap_intervals: number;
  sample_count: number;
}

export function systemdStateLabel(state: string | null | undefined): string;

export function serviceAvailability(
  rows: ServiceAvailabilitySample[],
  from: string | number,
  to: string | number,
  maxGapSeconds?: number,
): ServiceAvailabilityResult[];
