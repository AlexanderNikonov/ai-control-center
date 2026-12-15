const transitionStyle = {
  appeared_in_cgroup: { label: 'Scope обнаружен', color: '#16845b' },
  no_longer_observed: { label: 'Scope не наблюдается', color: '#c58a16' },
  scope_population_changed: { label: 'Статус процессов изменён', color: '#64748b' },
};

export function selectContainerScopeChartEvents(events, from, to, limit = 8) {
  const start = from instanceof Date ? from.getTime() : Number.NaN;
  const end = to instanceof Date ? to.getTime() : Number.NaN;
  const max = Number.isFinite(limit) ? Math.min(20, Math.max(0, Math.trunc(limit))) : 8;
  if (!Number.isFinite(start) || !Number.isFinite(end) || start >= end || max === 0 || !Array.isArray(events)) return [];

  return events
    .map(event => {
      const style = transitionStyle[event?.event_type];
      const raw = typeof event?.observed_at === 'string' ? event.observed_at : '';
      const timestamp = raw.replace(' ', 'T');
      const zonedTimestamp = /(?:Z|[+-]\d{2}:\d{2})$/i.test(timestamp) ? timestamp : `${timestamp}Z`;
      const at = Date.parse(zonedTimestamp);
      return {
        at,
        marker: style && Number.isFinite(at) && typeof event?.container_id === 'string'
          && /^[a-f0-9]{64}$/.test(event.container_id)
          ? { at: new Date(at).toISOString(), label: style.label, color: style.color }
          : null,
      };
    })
    .filter(({ at, marker }) => marker && Number.isFinite(at) && at >= start && at <= end)
    .sort((a, b) => a.at - b.at)
    .slice(-max)
    .map(({ marker }) => marker);
}
