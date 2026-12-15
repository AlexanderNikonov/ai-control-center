export interface TokenDeltaSummary {
  tokens: number | null;
  coverage_seconds: number;
  intervals: number;
  missing_intervals: number;
}
export function sumModelTokenDeltas(
  samples: Array<Record<string, string | number | null | undefined>>,
  tokenKey: string,
  aggregation: 'raw' | 'rollup',
  fromMs: number,
  toMs: number,
  intervalSeconds?: number,
): TokenDeltaSummary;
