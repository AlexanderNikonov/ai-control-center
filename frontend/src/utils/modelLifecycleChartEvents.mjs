import { normalizeModelTelemetryTimestamp } from './modelTelemetryTimestamp.mjs';

const lifecycle = {
  loaded: { label: 'Модель готова', color: '#168253' },
  loading: { label: 'Начало загрузки', color: '#5974d9' },
  unloading: { label: 'Начало выгрузки', color: '#dc9a36' },
  unloaded: { label: 'Модель выгружена', color: '#64748b' },
  load_error: { label: 'Ошибка загрузки', color: '#b42335' },
  queued: { label: 'Ожидание загрузки', color: '#8c67cf' },
};

export function selectModelLifecycleChartEvents(events, from, to, limit = 8) {
  const start = from instanceof Date ? from.getTime() : Number.NaN;
  const end = to instanceof Date ? to.getTime() : Number.NaN;
  const max = Number.isFinite(limit) ? Math.min(20, Math.max(0, Math.trunc(limit))) : 8;
  if (!Number.isFinite(start) || !Number.isFinite(end) || start >= end || max === 0 || !Array.isArray(events)) return [];

  return events
    .map(event => {
      const normalized = normalizeModelTelemetryTimestamp(event?.observed_at);
      const at = normalized === null ? Number.NaN : Date.parse(normalized);
      const state = lifecycle[event?.to_status];
      const date = new Date(at);
      return {
        at,
        marker: state && Number.isFinite(date.getTime())
          ? { at: normalized, label: state.label, color: state.color }
          : null,
      };
    })
    .filter(({ at, marker }) => marker && Number.isFinite(at) && at >= start && at <= end)
    .sort((a, b) => a.at - b.at)
    .slice(-max)
    .map(({ marker }) => marker);
}
