/**
 * Estimates time-weighted GPU states from adjacent raw observations only.
 * The left observation is held until the next sample; intervals beyond the
 * source cadence tolerance are excluded rather than counted as downtime.
 */
export function summarizeGpuObservedDurations(samples, expectedIntervalSeconds, thresholds = {}) {
  const cadence = Number.isFinite(expectedIntervalSeconds) && expectedIntervalSeconds > 0
    ? expectedIntervalSeconds
    : null;
  const warningThreshold = finiteThreshold(thresholds.warning);
  const criticalThreshold = finiteThreshold(thresholds.critical);
  const result = {
    utilizationObservedSeconds: 0,
    activeSeconds: 0,
    idleSeconds: 0,
    temperatureObservedSeconds: 0,
    warningSeconds: warningThreshold === null ? null : 0,
    criticalSeconds: criticalThreshold === null ? null : 0,
    measuredIntervals: 0,
    excludedGapIntervals: 0,
  };
  if (cadence === null || !Array.isArray(samples)) return result;

  const ordered = samples
    .map(sample => ({
      at: Date.parse(sample?.sampled_at),
      utilization: finiteValue(sample?.gpu_utilization_percent),
      temperature: finiteValue(sample?.temperature_c),
    }))
    .filter(sample => Number.isFinite(sample.at))
    .sort((left, right) => left.at - right.at);

  for (let index = 0; index < ordered.length - 1; index += 1) {
    const current = ordered[index];
    const next = ordered[index + 1];
    const intervalSeconds = (next.at - current.at) / 1000;
    if (intervalSeconds <= 0) continue;
    if (intervalSeconds > cadence * 1.75) {
      result.excludedGapIntervals += 1;
      continue;
    }
    result.measuredIntervals += 1;
    if (current.utilization !== null) {
      result.utilizationObservedSeconds += intervalSeconds;
      if (current.utilization >= 1) result.activeSeconds += intervalSeconds;
      else result.idleSeconds += intervalSeconds;
    }
    if (current.temperature !== null) {
      result.temperatureObservedSeconds += intervalSeconds;
      if (warningThreshold !== null && current.temperature >= warningThreshold) result.warningSeconds += intervalSeconds;
      if (criticalThreshold !== null && current.temperature >= criticalThreshold) result.criticalSeconds += intervalSeconds;
    }
  }

  return result;
}

function finiteValue(value) {
  if (value === null || value === undefined || value === 'N/A') return null;
  const parsed = Number(value);
  return Number.isFinite(parsed) ? parsed : null;
}

function finiteThreshold(value) {
  const parsed = finiteValue(value);
  return parsed === null || parsed < 0 ? null : parsed;
}
