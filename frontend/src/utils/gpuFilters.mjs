export const defaultGpuFilters = Object.freeze({
  search: '',
  activity: 'all',
  sort: 'index',
  view: 'cards',
  selected_uuids: [],
  compare_open: false,
  heatmap_metric: 'utilization',
  heatmap_period: '1h',
});

const activities = new Set(['all', 'active', 'idle']);
const sorts = new Set(['index', 'utilization', 'temperature', 'memory', 'power']);
const views = new Set(['cards', 'table']);
const heatmapMetrics = new Set(['utilization', 'temperature', 'memory']);
const periods = new Set(['live', '5m', '15m', '30m', '1h', '3h', '6h', '12h', '24h', 'today', 'yesterday', '7d', '30d', '90d', 'month', 'previous-month', '1y', 'all', 'custom']);

export function normalizeGpuFilters(value) {
  const source = value && typeof value === 'object' && !Array.isArray(value) ? value : {};
  const search = typeof source.search === 'string' && source.search.length <= 100 && !/[\u0000-\u001f\u007f]/u.test(source.search)
    ? source.search.trim()
    : '';
  const selected = Array.isArray(source.selected_uuids)
    ? [...new Set(source.selected_uuids.filter(uuid => typeof uuid === 'string' && uuid.length <= 100 && /^[A-Za-z0-9._:-]+$/.test(uuid)))].slice(0, 4)
    : [];

  return {
    search,
    activity: activities.has(source.activity) ? source.activity : defaultGpuFilters.activity,
    sort: sorts.has(source.sort) ? source.sort : defaultGpuFilters.sort,
    view: views.has(source.view) ? source.view : defaultGpuFilters.view,
    selected_uuids: selected,
    compare_open: source.compare_open === true && selected.length >= 2,
    heatmap_metric: heatmapMetrics.has(source.heatmap_metric) ? source.heatmap_metric : defaultGpuFilters.heatmap_metric,
    heatmap_period: periods.has(source.heatmap_period) ? source.heatmap_period : defaultGpuFilters.heatmap_period,
  };
}

export function readGpuFilters(storage, key) {
  try {
    const raw = storage.getItem(key);
    return raw === null ? null : normalizeGpuFilters(JSON.parse(raw));
  } catch {
    return null;
  }
}

export function writeGpuFilters(storage, key, value) {
  try {
    storage.setItem(key, JSON.stringify(normalizeGpuFilters(value)));
    return true;
  } catch {
    return false;
  }
}
