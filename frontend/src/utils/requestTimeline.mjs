const numberOrNull = value => {
  if (value === null || value === undefined || value === '') return null;
  const parsed = Number(value);
  return Number.isFinite(parsed) ? parsed : null;
};

function parseTelemetryTimestamp(value) {
  if (typeof value !== 'string' || value.trim() === '') return Number.NaN;
  const normalized = value.trim().replace(' ', 'T');
  const dateParts = /^(\d{4})-(\d{2})-(\d{2})(?:T|$)/.exec(normalized);
  if (!dateParts) return Number.NaN;
  const [, yearText, monthText, dayText] = dateParts;
  const year = Number(yearText);
  const month = Number(monthText);
  const day = Number(dayText);
  const calendarDate = new Date(Date.UTC(year, month - 1, day));
  if (calendarDate.getUTCFullYear() !== year || calendarDate.getUTCMonth() !== month - 1 || calendarDate.getUTCDate() !== day) return Number.NaN;

  const timestamp = /(?:Z|[+-]\d{2}:\d{2})$/i.test(normalized)
    ? Date.parse(normalized)
    : Date.parse(`${normalized}Z`);
  return Number.isFinite(timestamp) ? timestamp : Number.NaN;
}

/** Build measured, server-wide telemetry series for one request interval. */
export function buildRequestTimeline(gpuRows, systemRows, expectedIntervalSeconds = 5) {
  const intervalMs = Math.max(1000, Number(expectedIntervalSeconds) * 1000 || 5000);
  const gpuBuckets = new Map();
  for (const row of gpuRows ?? []) {
    const time = parseTelemetryTimestamp(row.sampled_at);
    if (!Number.isFinite(time)) continue;
    const bucketAt = Math.floor(time / intervalMs) * intervalMs;
    const bucket = gpuBuckets.get(bucketAt) ?? { util: [], temp: [], used: 0, total: 0, vramGpuCount: 0, power: 0, powerCount: 0 };
    for (const [field, key] of [['gpu_utilization_percent', 'util'], ['temperature_c', 'temp']]) {
      const value = numberOrNull(row[field]);
      if (value !== null) bucket[key].push(value);
    }
    const used = numberOrNull(row.memory_used_bytes);
    const total = numberOrNull(row.memory_total_bytes);
    if (used !== null && total !== null && total > 0) {
      bucket.used += used;
      bucket.total += total;
      bucket.vramGpuCount += 1;
    }
    const power = numberOrNull(row.power_usage_watts);
    if (power !== null) { bucket.power += power; bucket.powerCount += 1; }
    gpuBuckets.set(bucketAt, bucket);
  }

  const gpu = [...gpuBuckets.entries()].sort(([a], [b]) => a - b);
  const system = (systemRows ?? []).map(row => ({ time: parseTelemetryTimestamp(row.sampled_at), row }))
    .filter(point => Number.isFinite(point.time)).sort((a, b) => a.time - b.time);
  const asValues = (rows, read) => rows.map(point => [new Date(Array.isArray(point) ? point[0] : point.time).toISOString(), read(point)]);
  const mean = values => values.length ? values.reduce((sum, value) => sum + value, 0) / values.length : null;

  return {
    gpuUtilization: asValues(gpu, ([, bucket]) => mean(bucket.util)),
    gpuMaxTemperature: asValues(gpu, ([, bucket]) => bucket.temp.length ? Math.max(...bucket.temp) : null),
    gpuVramPercent: asValues(gpu, ([, bucket]) => bucket.total > 0 ? bucket.used / bucket.total * 100 : null),
    gpuPower: asValues(gpu, ([, bucket]) => bucket.powerCount ? bucket.power : null),
    cpuUtilization: asValues(system, ({ row }) => numberOrNull(row.cpu_usage_percent)),
    memoryPercent: asValues(system, ({ row }) => {
      const used = numberOrNull(row.memory_used_bytes);
      const total = numberOrNull(row.memory_total_bytes);
      return used !== null && total !== null && total > 0 ? used / total * 100 : null;
    }),
    counts: {
      gpuBuckets: gpu.length,
      systemSamples: system.length,
      maxGpuCardsPerBucket: gpu.reduce((max, [, bucket]) => Math.max(max, bucket.util.length, bucket.temp.length, bucket.powerCount, bucket.vramGpuCount), 0),
      maxVramCardsPerBucket: gpu.reduce((max, [, bucket]) => Math.max(max, bucket.vramGpuCount), 0),
    },
  };
}

export function requestTimelineRange(request, paddingSeconds = 30, maxWindowSeconds = 3600) {
  const start = parseTelemetryTimestamp(request.started_at);
  const end = request.finished_at ? parseTelemetryTimestamp(request.finished_at) : null;
  if (!Number.isFinite(start) || end === null || !Number.isFinite(end) || end < start) return null;
  const queueMs = numberOrNull(request.queue_wait_ms) ?? 0;
  let from = start - Math.max(0, queueMs) - paddingSeconds * 1000;
  let to = end + paddingSeconds * 1000;
  const truncated = to - from > maxWindowSeconds * 1000;
  if (truncated) from = to - maxWindowSeconds * 1000;
  return { from: new Date(from).toISOString(), to: new Date(to).toISOString(), truncated };
}
