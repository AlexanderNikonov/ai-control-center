export const sharedTelemetryPeriodEvent = 'ai-control-center:telemetry-period';

export function publishTelemetryPeriod(range, storage, eventTarget, source) {
  const from = range?.from instanceof Date ? range.from.getTime() : Number.NaN;
  const to = range?.to instanceof Date ? range.to.getTime() : Number.NaN;
  if (typeof range?.period !== 'string' || !range.period || !Number.isFinite(from) || !Number.isFinite(to) || from >= to) {
    throw new TypeError('Invalid telemetry time range');
  }

  const detail = {
    period: range.period,
    from: new Date(from).toISOString(),
    to: new Date(to).toISOString(),
    ...(source ? { source } : {}),
  };
  storage.setItem('telemetry_global_period', detail.period);
  storage.setItem('telemetry_global_from', detail.from);
  storage.setItem('telemetry_global_to', detail.to);
  eventTarget.dispatchEvent(new CustomEvent(sharedTelemetryPeriodEvent, { detail }));
  return detail;
}
