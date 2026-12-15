/**
 * Adds a small unlabeled plotting margin below zero when a measured series is
 * flat at zero. Without it, that real line is clipped/indistinguishable from
 * the time-axis baseline. Samples and tooltip values are never modified.
 */
export function telemetryYAxisBounds(series, min, max) {
  const measured = (Array.isArray(series) ? series : [])
    .flatMap(line => Array.isArray(line?.values) ? line.values : [])
    .map(point => point?.[1])
    .filter(value => typeof value === 'number' && Number.isFinite(value));
  const hasFlatZeroSeries = (Array.isArray(series) ? series : []).some((line) => {
    const values = (Array.isArray(line?.values) ? line.values : [])
      .map(point => point?.[1])
      .filter(value => typeof value === 'number' && Number.isFinite(value));
    return values.length >= 2 && values.every(value => value === 0);
  });

  if (!hasFlatZeroSeries || (typeof min === 'number' && min > 0)) {
    return { min, max, zeroHeadroom: false };
  }

  const positiveMax = measured.reduce((value, sample) => Math.max(value, sample), 0);
  if (positiveMax === 0) {
    if (typeof max === 'number' && max > 0) {
      const lower = typeof min === 'number' && min < 0 ? min : -(max * 0.04);
      return { min: lower, max, zeroHeadroom: true };
    }
    return {
      min: typeof min === 'number' && min < 0 ? min : -1,
      max: typeof max === 'number' ? max : 1,
      zeroHeadroom: true,
    };
  }

  const upper = typeof max === 'number' && max > 0 ? max : positiveMax;
  const lower = typeof min === 'number' && min < 0 ? min : -(upper * 0.04);
  return { min: lower, max, zeroHeadroom: true };
}
