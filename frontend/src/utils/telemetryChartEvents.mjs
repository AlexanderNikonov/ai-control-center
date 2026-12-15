const severityColors = { warning: '#c58a16', error: '#d45d57', critical: '#b42335' };

export function selectTelemetryChartEvents(events, from, to, limit = 8) {
  const start = from instanceof Date ? from.getTime() : Number.NaN;
  const end = to instanceof Date ? to.getTime() : Number.NaN;
  const max = Number.isFinite(limit) ? Math.min(20, Math.max(0, Math.trunc(limit))) : 8;
  if (!Number.isFinite(start) || !Number.isFinite(end) || start >= end || max === 0 || !Array.isArray(events)) return [];

  return events
    .map(event => ({ event, at: Date.parse(event?.occurred_at) }))
    .filter(({ event, at }) => Number.isFinite(at) && at >= start && at <= end && typeof event.event_code === 'string' && event.event_code.length > 0)
    .sort((a, b) => b.at - a.at)
    .slice(0, max)
    .sort((a, b) => a.at - b.at)
    .map(({ event }) => ({ at: event.occurred_at, label: event.event_code, color: severityColors[event.severity] ?? '#64748b' }));
}
