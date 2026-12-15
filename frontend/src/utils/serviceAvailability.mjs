import { normalizeModelTelemetryTimestamp } from './modelTelemetryTimestamp.mjs';

function time(value) {
  const normalized = normalizeModelTelemetryTimestamp(value);
  if (normalized === null) return null;
  const parsed = Date.parse(normalized);
  return Number.isFinite(parsed) ? parsed : null;
}

const SYSTEMD_STATE_LABELS = Object.freeze({
  active: 'Работает',
  inactive: 'Остановлена',
  failed: 'Ошибка',
  activating: 'Запускается',
  deactivating: 'Останавливается',
  reloading: 'Перезагружается',
  maintenance: 'Обслуживание',
  unknown: 'Неизвестно',
  unavailable: 'Недоступна',
});

export function systemdStateLabel(state) {
  if (typeof state !== 'string' || state.length === 0) return SYSTEMD_STATE_LABELS.unknown;
  return SYSTEMD_STATE_LABELS[state] ?? SYSTEMD_STATE_LABELS.unknown;
}

export function serviceAvailability(rows, from, to, maxGapSeconds = 90) {
  const start = typeof from === 'number' ? from : time(from);
  const end = typeof to === 'number' ? to : time(to);
  if (start === null || end === null || end <= start || !Number.isFinite(maxGapSeconds) || maxGapSeconds <= 0) return [];

  const grouped = new Map();
  for (const row of rows) {
    if (typeof row?.unit !== 'string' || row.unit.length === 0) continue;
    const sampledAt = time(row.sampled_at);
    if (sampledAt === null || sampledAt < start || sampledAt > end) continue;
    const samples = grouped.get(row.unit) ?? [];
    samples.push({ sampledAt, activeState: row.active_state });
    grouped.set(row.unit, samples);
  }

  const maxGapMs = maxGapSeconds * 1000;
  const rangeSeconds = (end - start) / 1000;
  return [...grouped.entries()].sort(([a], [b]) => a.localeCompare(b)).map(([unit, samples]) => {
    samples.sort((a, b) => a.sampledAt - b.sampledAt);
    let activeSeconds = 0;
    let notActiveSeconds = 0;
    let unknownStateSeconds = 0;
    let gapIntervals = 0;
    for (let index = 1; index < samples.length; index++) {
      const previous = samples[index - 1];
      const current = samples[index];
      const elapsedMs = current.sampledAt - previous.sampledAt;
      if (elapsedMs <= 0) continue;
      if (elapsedMs > maxGapMs) {
        gapIntervals++;
        continue;
      }
      const intervalStart = Math.max(start, previous.sampledAt);
      const intervalEnd = Math.min(end, current.sampledAt);
      const duration = Math.max(0, (intervalEnd - intervalStart) / 1000);
      if (previous.activeState === 'active') activeSeconds += duration;
      else if (typeof previous.activeState === 'string' && previous.activeState.length > 0) notActiveSeconds += duration;
      else unknownStateSeconds += duration;
    }
    const coverageSeconds = activeSeconds + notActiveSeconds + unknownStateSeconds;
    return {
      unit,
      active_seconds: activeSeconds,
      not_active_seconds: notActiveSeconds,
      unknown_state_seconds: unknownStateSeconds,
      observed_seconds: coverageSeconds,
      missing_seconds: Math.max(0, rangeSeconds - coverageSeconds),
      coverage_percent: rangeSeconds > 0 ? coverageSeconds * 100 / rangeSeconds : 0,
      gap_intervals: gapIntervals,
      sample_count: samples.length,
    };
  });
}
