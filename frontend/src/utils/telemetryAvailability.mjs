import { inferTelemetryCadenceMs } from './telemetryCadence.mjs';

/**
 * Summarizes data availability without filling missing samples with values.
 * A gap is an interval between measured points that exceeds the source cadence,
 * or a run of explicit nulls between two measured points.
 */
export function summarizeTelemetryAvailability(series, expectedIntervalSeconds) {
  let latestMeasuredMs = null;
  let gapCount = 0;
  const expectedMs = Number.isFinite(expectedIntervalSeconds) && expectedIntervalSeconds > 0
    ? expectedIntervalSeconds * 1000
    : null;

  for (const line of series ?? []) {
    const values = Array.isArray(line?.values) ? line.values : [];
    const ordered = values
      .map(([at, value]) => ({ at: Date.parse(at), value }))
      .filter(point => Number.isFinite(point.at))
      .sort((left, right) => left.at - right.at);

    const intervals = ordered.slice(1)
      .map((point, index) => point.at - ordered[index].at)
      .filter(delta => delta > 0);
    const observedCadenceMs = inferTelemetryCadenceMs(intervals);
    const cadenceMs = Math.max(expectedMs ?? 0, observedCadenceMs ?? 0);
    const gapLimitMs = Math.max(cadenceMs * 2.5, expectedMs === null ? 0 : expectedMs * 3);

    let previousMeasuredMs = null;
    let nullBetweenMeasurements = false;
    for (const point of ordered) {
      if (point.value == null) {
        if (previousMeasuredMs !== null) nullBetweenMeasurements = true;
        continue;
      }

      if (latestMeasuredMs === null || point.at > latestMeasuredMs) latestMeasuredMs = point.at;
      if (previousMeasuredMs !== null) {
        const cadenceGap = gapLimitMs > 0 && point.at - previousMeasuredMs > gapLimitMs;
        if (cadenceGap || nullBetweenMeasurements) gapCount += 1;
      }
      previousMeasuredMs = point.at;
      nullBetweenMeasurements = false;
    }
  }

  return {
    latestMeasuredAt: latestMeasuredMs === null ? null : new Date(latestMeasuredMs).toISOString(),
    gapCount,
  };
}
