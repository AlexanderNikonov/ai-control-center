function number(value) {
  if (typeof value !== 'number' && typeof value !== 'string') return null;
  if (typeof value === 'string' && value.trim() === '') return null;
  const parsed = Number(value);
  return Number.isFinite(parsed) ? parsed : null;
}

export function networkCounterDeltaSeries(rows, metrics) {
  const grouped = new Map();
  for (const point of rows) {
    const name = String(point.interface_name ?? 'неизвестно');
    const values = grouped.get(name) ?? [];
    values.push(point);
    grouped.set(name, values);
  }

  const series = [];
  for (const [name, points] of [...grouped.entries()].sort(([a], [b]) => a.localeCompare(b))) {
    points.sort((a, b) => String(a.sampled_at).localeCompare(String(b.sampled_at)));
    for (const metric of metrics) {
      let previousTotal = null;
      let previousAt = null;
      const values = points.map(point => {
        const total = number(point[metric.field]);
        const explicitDelta = number(point[`${metric.field}_delta`]);
        const resets = number(point[`${metric.field}_counter_resets`]) ?? 0;
        const time = new Date(point.sampled_at).getTime();
        let delta = null;

        if (resets === 0 && explicitDelta !== null && explicitDelta >= 0) {
          delta = explicitDelta;
        } else if (resets === 0 && explicitDelta === null && total !== null
          && previousTotal !== null && previousAt !== null && time > previousAt && total >= previousTotal) {
          delta = total - previousTotal;
        }

        previousTotal = total;
        previousAt = Number.isFinite(time) ? time : null;
        return [point.sampled_at, delta];
      });
      series.push({ name: `${name} · ${metric.label}`, color: metric.color, values });
    }
  }
  return series;
}
