/**
 * Estimate cadence from the median of positive observed intervals. Choosing
 * the densest cluster makes mixed-resolution history look like a stream of
 * outages: a few short intervals can split the dominant, valid rollup cadence
 * into isolated symbols. The median tolerates a minority of short polls and
 * long outages; callers may still supply a known cadence from API metadata.
 *
 * @param {number[]} intervalsMs
 * @returns {number | null}
 */
export function inferTelemetryCadenceMs(intervalsMs) {
  const sorted = intervalsMs.filter(value => Number.isFinite(value) && value > 0).sort((a, b) => a - b);
  if (sorted.length < 2) return null;
  // With only two intervals there is no reliable median baseline. If one
  // interval is several times longer, prefer the repeated shorter cadence so
  // a short history can still reveal a genuine outage.
  if (sorted.length === 2 && sorted[1] > sorted[0] * 2.5) return sorted[0];
  const middle = Math.floor(sorted.length / 2);
  return sorted.length % 2 === 0
    ? (sorted[middle - 1] + sorted[middle]) / 2
    : sorted[middle];
}
