export interface GpuComparisonPoint {
  sampled_at: string;
  [metric: string]: string | number | null | undefined;
}
export interface GpuComparisonDevice {
  gpu_uuid: string;
  gpu_index: number | null;
}
export interface GpuComparisonHistory {
  points: GpuComparisonPoint[];
}
export interface GpuComparisonSeries {
  name: string;
  color: string;
  values: Array<[string, number | null]>;
}
export function buildGpuComparisonSeries(
  gpus: GpuComparisonDevice[],
  histories: Record<string, GpuComparisonHistory>,
  field: string,
  divisor?: number,
  names?: Record<string, string>,
): GpuComparisonSeries[];
