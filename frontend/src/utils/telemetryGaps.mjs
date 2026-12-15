import { inferTelemetryCadenceMs } from './telemetryCadence.mjs';

/**
 * Adds null points where a time series has a clear sampling gap. ECharts uses
 * these points with connectNulls=false so a line never implies measurements
 * existed during an outage.
 *
 * @param {Array<[string, number | null]>} values
 * @param {number | undefined} expectedIntervalSeconds
 * @returns {Array<[string, number | null]>}
 */
export function withGapMarkers(values, expectedIntervalSeconds) {
  const ordered = [...values].sort((a, b) => Date.parse(a[0]) - Date.parse(b[0]));
  const intervals = ordered.slice(1)
    .map((point, index) => Date.parse(point[0]) - Date.parse(ordered[index][0]))
    .filter(delta => Number.isFinite(delta) && delta > 0);

  const expectedMs = Number(expectedIntervalSeconds) * 1000;
  const hasExpectedCadence = Number.isFinite(expectedMs) && expectedMs > 0;
  // Use the median: a rare short polling interval must not make all ordinary
  // downsampled intervals look like outages and leave only isolated symbols.
  const observedCadence = inferTelemetryCadenceMs(intervals);
  if (!hasExpectedCadence && observedCadence === null) return ordered;
  const cadence = Math.max(hasExpectedCadence ? expectedMs : 0, observedCadence ?? 0);
  // Tolerate one missing observation at the actual cadence (two intervals
  // between measured points), even when rollup cadence is slower than the
  // nominal source interval. A sustained outage still becomes an explicit
  // null, and backend-provided nulls are never bridged.
  const gapLimit = Math.max(cadence * 2.5, hasExpectedCadence ? expectedMs * 3 : 0);
  const result = [];

  ordered.forEach((point, index) => {
    if (index > 0) {
      const previousTime = Date.parse(ordered[index - 1][0]);
      const currentTime = Date.parse(point[0]);
      const hasExplicitNull = ordered
        .slice(index - 1, index + 1)
        .some(candidate => candidate[1] === null);

      if (currentTime - previousTime > gapLimit && !hasExplicitNull) {
        result.push([
          new Date(previousTime + Math.floor((currentTime - previousTime) / 2)).toISOString(),
          null,
        ]);
      }
    }
    result.push(point);
  });

  return result;
}

