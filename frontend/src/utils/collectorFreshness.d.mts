import type { TelemetryStatusData } from '@/api/api';

export type CollectorFreshnessState = 'checking' | 'fresh' | 'stale' | 'degraded' | 'no_data' | 'unavailable';
export interface CollectorFreshness {
  state: CollectorFreshnessState;
  label: string;
  detail: string;
  heartbeatAge?: number | null;
  sampleAges?: Record<string, number | null>;
  lastSuccessAge?: number | null;
}

export function parseTelemetryTimestamp(value: string | null | undefined): number | null;
export function assessCollectorFreshness(payload: TelemetryStatusData | null, options?: {
  nowMs?: number;
  receivedAtMs?: number;
  unavailable?: boolean;
  staleAfterSeconds?: number;
}): CollectorFreshness;
export function formatFreshnessAge(seconds: number | null | undefined): string;
