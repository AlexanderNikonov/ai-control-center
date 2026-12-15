import { normalizeModelTelemetryTimestamp } from './modelTelemetryTimestamp.mjs';

const PALETTE = ['#596fe0', '#df8b42', '#239b83', '#9a65c7', '#cf5b70', '#4b91b8', '#9a862f', '#596779'];

function finiteNumber(value) {
  if (value === null || value === undefined || value === '') return null;
  const parsed = Number(value);
  return Number.isFinite(parsed) ? parsed : null;
}

export function stableModelColor(modelId) {
  let hash = 2166136261;
  for (const char of String(modelId)) {
    hash ^= char.codePointAt(0);
    hash = Math.imul(hash, 16777619);
  }
  return PALETTE[(hash >>> 0) % PALETTE.length];
}

export function modelRatePoints(samples, tokenKey, secondsKey, aggregation = 'raw') {
  let previousTokens = null;
  let previousSeconds = null;
  const points = [];

  for (const sample of samples) {
    const sampledAt = normalizeModelTelemetryTimestamp(sample?.sampled_at);
    if (sampledAt === null) {
      previousTokens = null;
      previousSeconds = null;
      continue;
    }
    const tokenTotal = finiteNumber(sample[tokenKey]);
    const secondsTotal = finiteNumber(sample[secondsKey]);
    const tokenDelta = aggregation === 'rollup'
      ? finiteNumber(sample[`${tokenKey}_delta`])
      : tokenTotal !== null && previousTokens !== null && tokenTotal >= previousTokens ? tokenTotal - previousTokens : null;
    const secondsDelta = aggregation === 'rollup'
      ? finiteNumber(sample[`${secondsKey}_delta`])
      : secondsTotal !== null && previousSeconds !== null && secondsTotal >= previousSeconds ? secondsTotal - previousSeconds : null;
    const tokenResets = finiteNumber(sample[`${tokenKey}_counter_resets`]);
    const secondsResets = finiteNumber(sample[`${secondsKey}_counter_resets`]);
    const resetSafe = aggregation !== 'rollup' || (tokenResets === 0 && secondsResets === 0);
    const rate = resetSafe && tokenDelta !== null && secondsDelta !== null && secondsDelta > 0
      ? tokenDelta / secondsDelta
      : null;

    previousTokens = tokenTotal;
    previousSeconds = secondsTotal;

    points.push({
      sampled_at: sampledAt,
      value: rate !== null && Number.isFinite(rate) ? rate : null,
    });
  }

  return points;
}

export function summarizeRates(points) {
  const values = points.map((point) => finiteNumber(point.value)).filter((value) => value !== null);
  if (!values.length) return { count: 0, average: null, maximum: null };
  return {
    count: values.length,
    average: values.reduce((sum, value) => sum + value, 0) / values.length,
    maximum: Math.max(...values),
  };
}

export function modelStateSegments(samples, fromMs, toMs, aggregation = 'raw', intervalSeconds = 15) {
  if (!Number.isFinite(fromMs) || !Number.isFinite(toMs) || toMs <= fromMs) return [];
  const durationMs = toMs - fromMs;
  return samples.flatMap((sample) => {
    const normalizedTimestamp = normalizeModelTelemetryTimestamp(sample?.sampled_at);
    if (normalizedTimestamp === null) return [];
    const timestamp = Date.parse(normalizedTimestamp);
    const bucketSeconds = aggregation === 'rollup' ? finiteNumber(sample.bucket_seconds) : intervalSeconds;
    if (bucketSeconds === null || bucketSeconds <= 0) return [];
    const start = Math.max(timestamp, fromMs);
    const end = Math.min(timestamp + bucketSeconds * 1000, toMs);
    if (end <= start) return [];

    let counts = {};
    if (aggregation === 'rollup') {
      const observations = sample.status_observations;
      if (observations && typeof observations === 'object' && !Array.isArray(observations)) {
        counts = Object.fromEntries(Object.entries(observations)
          .map(([status, value]) => [status, finiteNumber(value)])
          .filter((entry) => entry[1] !== null && entry[1] > 0));
      }
    } else if (typeof sample.status === 'string' && sample.status.length) {
      counts = { [sample.status]: 1 };
    }
    const total = Object.values(counts).reduce((sum, count) => sum + count, 0);
    if (!total) return [];
    return [{
      sampled_at: new Date(start).toISOString(),
      left_percent: ((start - fromMs) / durationMs) * 100,
      width_percent: ((end - start) / durationMs) * 100,
      observations: total,
      states: Object.entries(counts).map(([status, count]) => ({ status, count, share_percent: (count / total) * 100 })),
      aggregation,
    }];
  });
}
