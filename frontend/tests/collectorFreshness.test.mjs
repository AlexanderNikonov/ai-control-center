import test from 'node:test';
import assert from 'node:assert/strict';
import { assessCollectorFreshness, formatFreshnessAge, parseTelemetryTimestamp } from '../src/utils/collectorFreshness.mjs';

const now = Date.parse('2026-12-13T06:00:00Z');
const healthy = {
  collector: {
    status: 'healthy', last_success_at: '2026-12-13 05:59:58', heartbeat_age_seconds: 1,
    consecutive_errors: 0, queued_snapshots: 0,
  },
  latest_samples: { system: '2026-12-13 05:59:57', gpu: '2026-12-13 05:59:56' },
};

test('parses SQL timestamps as UTC and accepts explicit offsets', () => {
  assert.equal(parseTelemetryTimestamp('2026-12-13 05:59:58'), Date.parse('2026-12-13T05:59:58Z'));
  assert.equal(parseTelemetryTimestamp('2026-12-13T08:59:58+03:00'), Date.parse('2026-12-13T05:59:58Z'));
  assert.equal(parseTelemetryTimestamp('not a timestamp'), null);
});

test('marks collector fresh only when heartbeat, write and system/GPU samples are recent', () => {
  const result = assessCollectorFreshness(healthy, { nowMs: now, receivedAtMs: now - 1000 });
  assert.equal(result.state, 'fresh');
  assert.equal(result.label, 'Сбор работает');
  assert.equal(result.heartbeatAge, 2);
});

test('marks a stale heartbeat or stale required sample as stale', () => {
  const heartbeat = structuredClone(healthy);
  heartbeat.collector.heartbeat_age_seconds = 45;
  assert.equal(assessCollectorFreshness(heartbeat, { nowMs: now }).state, 'stale');

  const gpu = structuredClone(healthy);
  gpu.latest_samples.gpu = '2026-12-13 05:58:00';
  assert.equal(assessCollectorFreshness(gpu, { nowMs: now }).state, 'stale');
});

test('reports degraded collector and incomplete history honestly', () => {
  const degraded = structuredClone(healthy);
  degraded.collector.consecutive_errors = 1;
  assert.equal(assessCollectorFreshness(degraded, { nowMs: now }).state, 'degraded');

  const missing = structuredClone(healthy);
  missing.latest_samples.system = null;
  assert.equal(assessCollectorFreshness(missing, { nowMs: now }).state, 'no_data');
});

test('does not call an absent, invalid or old client snapshot fresh', () => {
  assert.equal(assessCollectorFreshness(null, { nowMs: now }).state, 'unavailable');
  assert.equal(assessCollectorFreshness(healthy, { nowMs: now, unavailable: true }).state, 'unavailable');
  assert.equal(assessCollectorFreshness(healthy, { nowMs: now, receivedAtMs: now - 70_000 }).state, 'unavailable');
  const future = structuredClone(healthy);
  future.latest_samples.system = '2026-12-13 06:03:00';
  assert.equal(assessCollectorFreshness(future, { nowMs: now }).state, 'no_data');
});

test('formats stale ages in a compact Russian label', () => {
  assert.equal(formatFreshnessAge(0.5), 'только что');
  assert.equal(formatFreshnessAge(12.9), '12 с назад');
  assert.equal(formatFreshnessAge(130), '2 мин назад');
  assert.equal(formatFreshnessAge(null), 'нет данных');
});
