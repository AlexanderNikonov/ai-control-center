const REQUIRED_SAMPLE_KEYS = ['system', 'gpu'];

export function parseTelemetryTimestamp(value) {
  if (typeof value !== 'string' || value.trim() === '') return null;
  const text = value.trim();
  const normalized = /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d+)?$/.test(text)
    ? `${text.replace(' ', 'T')}Z`
    : text;
  const parsed = Date.parse(normalized);
  return Number.isFinite(parsed) ? parsed : null;
}

function ageSeconds(timestampMs, nowMs) {
  if (!Number.isFinite(timestampMs)) return null;
  const age = (nowMs - timestampMs) / 1000;
  if (age < -60) return null;
  return Math.max(0, age);
}

/**
 * Determine freshness from persisted samples and the collector heartbeat.
 * `receivedAtMs` is the time this client received the last successful status
 * response; it lets the UI age out an otherwise frozen snapshot.
 */
export function assessCollectorFreshness(payload, { nowMs = Date.now(), receivedAtMs = nowMs, unavailable = false, staleAfterSeconds = 30 } = {}) {
  if (unavailable || !payload || !Number.isFinite(receivedAtMs)) {
    return { state: 'unavailable', label: 'Нет связи', detail: 'Не удалось получить состояние сборщика.' };
  }

  const responseAge = ageSeconds(receivedAtMs, nowMs);
  if (responseAge === null || responseAge > staleAfterSeconds * 2) {
    return { state: 'unavailable', label: 'Нет связи', detail: 'Ответ о состоянии сбора устарел.' };
  }

  const collector = payload.collector;
  const samples = payload.latest_samples;
  if (!collector || !samples) {
    return { state: 'no_data', label: 'Нет данных', detail: 'Сборщик или сохранённые измерения ещё не обнаружены.' };
  }

  const heartbeatAge = Number.isFinite(collector.heartbeat_age_seconds)
    ? Math.max(0, collector.heartbeat_age_seconds + responseAge)
    : null;
  const sampleAges = Object.fromEntries(REQUIRED_SAMPLE_KEYS.map((key) => {
    const parsed = parseTelemetryTimestamp(samples[key]);
    return [key, parsed === null ? null : ageSeconds(parsed, nowMs)];
  }));
  const lastSuccessMs = parseTelemetryTimestamp(collector.last_success_at);
  const lastSuccessAge = lastSuccessMs === null ? null : ageSeconds(lastSuccessMs, nowMs);

  if (heartbeatAge === null || lastSuccessAge === null || Object.values(sampleAges).some(age => age === null)) {
    return { state: 'no_data', label: 'Нет полных данных', detail: 'Для оценки свежести нужны heartbeat и последние системные и GPU измерения.', heartbeatAge, sampleAges, lastSuccessAge };
  }

  const degraded = collector.status !== 'healthy'
    || Number(collector.consecutive_errors) > 0
    || Number(collector.queued_snapshots) > 0;
  const newestRequiredAge = Math.max(heartbeatAge, lastSuccessAge, ...Object.values(sampleAges));
  if (newestRequiredAge > staleAfterSeconds) {
    return { state: 'stale', label: 'Данные устарели', detail: 'Heartbeat или последние сохранённые измерения старше допустимого интервала.', heartbeatAge, sampleAges, lastSuccessAge };
  }
  if (degraded) {
    return { state: 'degraded', label: 'Сбор с ошибками', detail: 'Коллектор сообщает о проблеме, ошибках или очереди записи.', heartbeatAge, sampleAges, lastSuccessAge };
  }
  return { state: 'fresh', label: 'Сбор работает', detail: 'Heartbeat и последние системные и GPU измерения свежие.', heartbeatAge, sampleAges, lastSuccessAge };
}

export function formatFreshnessAge(seconds) {
  if (!Number.isFinite(seconds)) return 'нет данных';
  if (seconds < 1) return 'только что';
  if (seconds < 60) return `${Math.floor(seconds)} с назад`;
  const minutes = Math.floor(seconds / 60);
  return `${minutes} мин назад`;
}
