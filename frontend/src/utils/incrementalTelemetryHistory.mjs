import { normalizeModelTelemetryTimestamp } from './modelTelemetryTimestamp.mjs';

function timestampMs(value) {
  const normalized = normalizeModelTelemetryTimestamp(value);
  if (normalized === null) return null;
  const parsed = Date.parse(normalized);
  return Number.isFinite(parsed) ? parsed : null;
}

export function nextTelemetryHistoryFrom(rows, windowFrom, overlapSeconds = 10, timestampField = 'sampled_at') {
  const windowStart = windowFrom instanceof Date ? windowFrom.getTime() : Number.NaN;
  if (!Number.isFinite(windowStart) || !Array.isArray(rows) || rows.length === 0) {
    return Number.isFinite(windowStart) ? new Date(windowStart) : null;
  }

  let latest = null;
  for (const row of rows) {
    const time = timestampMs(row?.[timestampField]);
    if (time !== null && (latest === null || time > latest)) latest = time;
  }
  if (latest === null) return new Date(windowStart);

  const overlap = Number.isFinite(overlapSeconds) ? Math.max(0, overlapSeconds) * 1000 : 10_000;
  return new Date(Math.max(windowStart, latest - overlap));
}

export function mergeTelemetryHistoryRows(existing, incoming, windowFrom, entityKeys = [], maxRows = 5000, timestampField = 'sampled_at') {
  const windowStart = windowFrom instanceof Date ? windowFrom.getTime() : Number.NaN;
  if (!Number.isFinite(windowStart)) return Array.isArray(incoming) ? incoming : [];

  const merged = new Map();
  for (const [source, rows] of [['existing', existing], ['incoming', incoming]]) {
    if (!Array.isArray(rows)) continue;
    for (const row of rows) {
      const time = timestampMs(row?.[timestampField]);
      if (time === null || time < windowStart) continue;
      const entities = entityKeys.map(key => String(row?.[key] ?? ''));
      const key = JSON.stringify([time, ...entities]);
      if (source === 'incoming' || !merged.has(key)) merged.set(key, row);
    }
  }

  const cap = Number.isFinite(maxRows) ? Math.max(1, Math.trunc(maxRows)) : 5000;
  return [...merged.entries()]
    .sort(([, a], [, b]) => timestampMs(a[timestampField]) - timestampMs(b[timestampField]))
    .slice(-cap)
    .map(([, row]) => row);
}
