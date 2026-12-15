function number(value) {
  if (typeof value !== 'number' && typeof value !== 'string') return null;
  if (typeof value === 'string' && value.trim() === '') return null;
  const parsed = Number(value);
  return Number.isFinite(parsed) ? parsed : null;
}

export function blockIoRateSeries(rows, metrics, expectedIntervalSeconds = 5) {
  const grouped = new Map();
  for (const point of rows) {
    const device = String(point.device_name ?? 'неизвестно');
    const points = grouped.get(device) ?? [];
    points.push(point);
    grouped.set(device, points);
  }

  const output = [];
  for (const [device, points] of [...grouped.entries()].sort(([a], [b]) => a.localeCompare(b))) {
    points.sort((a, b) => String(a.sampled_at).localeCompare(String(b.sampled_at)));
    for (const metric of metrics) {
      let previousValue = null;
      let previousAt = null;
      const values = points.map(point => {
        const total = number(point[metric.field]);
        const explicitDelta = number(point[`${metric.field}_delta`]);
        const resets = number(point[`${metric.field}_counter_resets`]) ?? 0;
        const time = new Date(point.sampled_at).getTime();
        let rate = null;
        if (resets === 0 && explicitDelta !== null && explicitDelta >= 0) {
          const bucketSeconds = number(point.bucket_seconds);
          if (bucketSeconds && bucketSeconds > 0) rate = metric.transform(explicitDelta / bucketSeconds);
        } else if (resets === 0 && explicitDelta === null && total !== null
          && previousValue !== null && previousAt !== null && Number.isFinite(time) && time > previousAt
          && total >= previousValue) {
          const elapsedSeconds = (time - previousAt) / 1000;
          if (elapsedSeconds <= Math.max(15, expectedIntervalSeconds * 3)) {
            rate = metric.transform((total - previousValue) / elapsedSeconds);
          }
        }
        previousValue = total;
        previousAt = Number.isFinite(time) ? time : null;
        return [point.sampled_at, rate];
      });
      output.push({ name: `${device} · ${metric.label}`, color: metric.color, values });
    }
  }
  return output;
}
