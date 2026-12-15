export interface ModelRatePoint {
  sampled_at: string;
  value: number | null;
}

export function stableModelColor(modelId: string): string;
export function modelRatePoints(
  samples: Array<Record<string, string | number | null | undefined>>,
  tokenKey: string,
  secondsKey: string,
  aggregation?: 'raw' | 'rollup',
): ModelRatePoint[];
export function summarizeRates(points: ModelRatePoint[]): {
  count: number;
  average: number | null;
  maximum: number | null;
};
export interface ModelStateSegment {
  sampled_at: string;
  left_percent: number;
  width_percent: number;
  observations: number;
  states: Array<{ status: string; count: number; share_percent: number }>;
  aggregation: 'raw' | 'rollup';
}
export function modelStateSegments(
  samples: Array<Record<string, unknown>>,
  fromMs: number,
  toMs: number,
  aggregation?: 'raw' | 'rollup',
  intervalSeconds?: number,
): ModelStateSegment[];
