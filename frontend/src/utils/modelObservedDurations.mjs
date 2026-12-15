import { normalizeModelTelemetryTimestamp } from './modelTelemetryTimestamp.mjs';

const finite = value => {
  if (value === null || value === undefined || value === '') return null;
  const parsed = Number(value);
  return Number.isFinite(parsed) ? parsed : null;
};

const STATUS_KEYS = ['loaded', 'loading', 'queued', 'unloading', 'unloaded', 'load_error', 'unknown'];

/**
 * Sum only intervals represented by stored router observations.
 * Raw samples cover one source cadence; rollups distribute their measured
 * bucket by stored categorical observation counts. Missing time stays missing.
 */
export function modelObservedDurations(samples, fromMs, toMs, aggregation = 'raw', intervalSeconds = 15) {
  const result = {
    coveredSeconds: 0,
    stateSeconds: Object.fromEntries(STATUS_KEYS.map(key => [key, 0])),
    loadedSeconds: 0,
    servingSeconds: 0,
    idleSeconds: 0,
    workloadCoverageSeconds: 0,
    workloadAvailable: aggregation === 'raw',
    coveragePercent: 0,
  };
  if (!Array.isArray(samples) || !Number.isFinite(fromMs) || !Number.isFinite(toMs) || toMs <= fromMs) return result;

  const points = samples.flatMap(sample => {
    const timestamp = normalizeModelTelemetryTimestamp(sample?.sampled_at);
    if (timestamp === null) return [];
    return [{ sample, timestamp: Date.parse(timestamp) }];
  }).sort((a, b) => a.timestamp - b.timestamp);

  let priorTimestamp = null;
  for (const { sample, timestamp } of points) {
    if (timestamp === priorTimestamp) continue;
    priorTimestamp = timestamp;
    const bucketSeconds = aggregation === 'rollup' ? finite(sample.bucket_seconds) : finite(intervalSeconds);
    if (bucketSeconds === null || bucketSeconds <= 0) continue;
    const bucketEnd = timestamp + bucketSeconds * 1000;
    // The rollup stores a distribution for the whole bucket. It cannot be
    // apportioned into a user-selected partial bucket without inventing time.
    if (aggregation === 'rollup' && (timestamp < fromMs || bucketEnd > toMs)) continue;
    const start = Math.max(timestamp, fromMs);
    const end = Math.min(bucketEnd, toMs);
    const duration = Math.max(0, (end - start) / 1000);
    if (duration <= 0) continue;

    let shares;
    if (aggregation === 'rollup' && sample.status_observations && typeof sample.status_observations === 'object') {
      const entries = Object.entries(sample.status_observations)
        .map(([status, count]) => [STATUS_KEYS.includes(status) ? status : 'unknown', finite(count)])
        .filter(([, count]) => count !== null && count > 0);
      const total = entries.reduce((sum, [, count]) => sum + count, 0);
      shares = total > 0 ? entries.map(([status, count]) => [status, count / total]) : [];
    } else {
      const status = STATUS_KEYS.includes(sample.status) ? sample.status : 'unknown';
      shares = [[status, 1]];
    }

    const shareTotal = shares.reduce((sum, [, share]) => sum + share, 0);
    if (shareTotal <= 0) continue;
    for (const [status, share] of shares) {
      const seconds = duration * (share / shareTotal);
      result.stateSeconds[status] += seconds;
      if (status === 'loaded') result.loadedSeconds += seconds;
    }
    result.coveredSeconds += duration;

    if (aggregation === 'raw' && sample.status === 'loaded') {
      const processing = finite(sample.requests_processing);
      if (processing !== null && processing >= 0) {
        result.workloadCoverageSeconds += duration;
        if (processing > 0) result.servingSeconds += duration;
        else result.idleSeconds += duration;
      }
    }
  }

  result.coveragePercent = Math.min(100, result.coveredSeconds / ((toMs - fromMs) / 1000) * 100);
  return result;
}
