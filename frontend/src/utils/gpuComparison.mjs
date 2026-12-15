const PALETTE = ['#53a7ff', '#f28c57', '#91cf74', '#ba92ff', '#e4bd5a', '#58c8bb', '#ef7790', '#8ba6c8', '#d485d0', '#b6c66a'];

function finiteNumber(value) {
  if (value === null || value === undefined || value === '') return null;
  const parsed = Number(value);
  return Number.isFinite(parsed) ? parsed : null;
}

export function buildGpuComparisonSeries(gpus, histories, field, divisor = 1, names = {}) {
  return gpus.map((gpu) => {
    const uuid = String(gpu.gpu_uuid ?? '');
    const points = histories[uuid]?.points ?? [];
    const values = [...points]
      .sort((left, right) => Date.parse(left.sampled_at) - Date.parse(right.sampled_at))
      .map((point) => {
        const value = finiteNumber(point[field]);
        return [point.sampled_at, value === null ? null : value / divisor];
      });
    const index = finiteNumber(gpu.gpu_index) ?? 0;
    return {
      name: names[uuid] ?? `GPU ${index}`,
      color: PALETTE[((index % PALETTE.length) + PALETTE.length) % PALETTE.length],
      values,
    };
  });
}
