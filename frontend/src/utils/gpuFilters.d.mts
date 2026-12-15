export interface GpuFilters {
  search: string;
  activity: 'all' | 'active' | 'idle';
  sort: 'index' | 'utilization' | 'temperature' | 'memory' | 'power';
  view: 'cards' | 'table';
  selected_uuids: string[];
  compare_open: boolean;
  heatmap_metric: 'utilization' | 'temperature' | 'memory';
  heatmap_period: string;
}

export const defaultGpuFilters: Readonly<GpuFilters>;
export function normalizeGpuFilters(value: unknown): GpuFilters;
export function readGpuFilters(storage: Storage, key: string): GpuFilters | null;
export function writeGpuFilters(storage: Storage, key: string, value: unknown): boolean;
