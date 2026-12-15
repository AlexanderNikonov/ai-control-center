function number(value) {
  if (typeof value !== 'number' && typeof value !== 'string') return null;
  if (typeof value === 'string' && value.trim() === '') return null;
  const parsed = Number(value);
  return Number.isFinite(parsed) ? parsed : null;
}

/** Average completed I/O service time, derived only from paired Linux block counters. */
export function diskLatencySeries(rows, expectedIntervalSeconds = 5, maxGapSeconds = 120) {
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
    for (const metric of [
      { operations: 'read_operations_total', time: 'read_time_ms_total', label: 'Чтение', color: '#54a6ff' },
      { operations: 'write_operations_total', time: 'write_time_ms_total', label: 'Запись', color: '#e99858' },
    ]) {
      let previousOperations = null;
      let previousTime = null;
      let previousAt = null;
      const values = points.map(point => {
        const operations = number(point[metric.operations]);
        const serviceTime = number(point[metric.time]);
        const operationDelta = number(point[`${metric.operations}_delta`]);
        const timeDelta = number(point[`${metric.time}_delta`]);
        const resets = number(point[`${metric.operations}_counter_resets`]) ?? 0;
        const timeResets = number(point[`${metric.time}_counter_resets`]) ?? 0;
        const at = new Date(point.sampled_at).getTime();
        let latency = null;

        if (Number.isFinite(at) && resets === 0 && timeResets === 0) {
          if (operationDelta !== null && timeDelta !== null && operationDelta > 0 && timeDelta >= 0) {
            latency = timeDelta / operationDelta;
          } else if (operationDelta === null && timeDelta === null && operations !== null && serviceTime !== null
            && previousOperations !== null && previousTime !== null && previousAt !== null && at > previousAt
            && operations > previousOperations && serviceTime >= previousTime
            && (at - previousAt) / 1000 <= Math.max(maxGapSeconds, expectedIntervalSeconds * 3)) {
            latency = (serviceTime - previousTime) / (operations - previousOperations);
          }
        }

        previousOperations = operations;
        previousTime = serviceTime;
        previousAt = Number.isFinite(at) ? at : null;
        return [point.sampled_at, latency !== null && Number.isFinite(latency) ? latency : null];
      });
      output.push({ name: `${device} · ${metric.label}`, color: metric.color, values });
    }
  }
  return output;
}
