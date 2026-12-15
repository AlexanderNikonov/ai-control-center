import test from 'node:test';
import assert from 'node:assert/strict';
import { serviceAvailability, systemdStateLabel } from '../src/utils/serviceAvailability.mjs';

test('translates known systemd states and hides raw unknown state codes', () => {
  assert.equal(systemdStateLabel('active'), 'Работает');
  assert.equal(systemdStateLabel('failed'), 'Ошибка');
  assert.equal(systemdStateLabel('activating'), 'Запускается');
  assert.equal(systemdStateLabel('vendor-private-state'), 'Неизвестно');
  assert.equal(systemdStateLabel(null), 'Неизвестно');
});

const at = seconds => new Date(Date.UTC(2026, 11, 13, 12, 0, seconds)).toISOString();

test('counts observed active and non-active intervals without assigning the leading gap', () => {
  const rows = [
    { unit: 'api.service', sampled_at: at(10), active_state: 'active' },
    { unit: 'api.service', sampled_at: at(40), active_state: 'inactive' },
    { unit: 'api.service', sampled_at: at(70), active_state: 'inactive' },
  ];
  const [summary] = serviceAvailability(rows, at(0), at(100), 30);
  assert.equal(summary.active_seconds, 30);
  assert.equal(summary.not_active_seconds, 30);
  assert.equal(summary.observed_seconds, 60);
  assert.equal(summary.missing_seconds, 40);
  assert.equal(summary.coverage_percent, 60);
});

test('parses SQL datetime samples as UTC so they remain inside the selected UTC period', () => {
  const rows = [
    { unit: 'api.service', sampled_at: '2026-12-13 12:00:00.000000', active_state: 'active' },
    { unit: 'api.service', sampled_at: '2026-12-13 12:00:30.000000', active_state: 'inactive' },
  ];
  const [summary] = serviceAvailability(rows, at(0), at(60), 30);
  assert.equal(summary.sample_count, 2);
  assert.equal(summary.active_seconds, 30);
  assert.equal(summary.not_active_seconds, 0);
  assert.equal(summary.coverage_percent, 50);
});

test('long sampling gaps remain unknown instead of becoming downtime or uptime', () => {
  const rows = [
    { unit: 'worker.service', sampled_at: at(0), active_state: 'active' },
    { unit: 'worker.service', sampled_at: at(30), active_state: 'active' },
    { unit: 'worker.service', sampled_at: at(200), active_state: 'failed' },
    { unit: 'worker.service', sampled_at: at(230), active_state: 'failed' },
  ];
  const [summary] = serviceAvailability(rows, at(0), at(260), 90);
  assert.equal(summary.active_seconds, 30);
  assert.equal(summary.not_active_seconds, 30);
  assert.equal(summary.missing_seconds, 200);
  assert.equal(summary.gap_intervals, 1);
});

test('sorts samples and keeps unknown active states separate from non-active states', () => {
  const rows = [
    { unit: 'service.service', sampled_at: at(20), active_state: 'unknown' },
    { unit: 'service.service', sampled_at: at(0), active_state: 'active' },
    { unit: 'service.service', sampled_at: at(10), active_state: null },
    { unit: '', sampled_at: at(10), active_state: 'active' },
  ];
  const [summary] = serviceAvailability(rows, at(0), at(30), 15);
  assert.equal(summary.active_seconds, 10);
  assert.equal(summary.unknown_state_seconds, 10);
  assert.equal(summary.not_active_seconds, 0);
  assert.equal(summary.observed_seconds, 20);
});

test('rejects invalid ranges and ignores samples outside the selected period', () => {
  assert.deepEqual(serviceAvailability([], at(10), at(10)), []);
  const [summary] = serviceAvailability([
    { unit: 'api.service', sampled_at: at(-5), active_state: 'failed' },
    { unit: 'api.service', sampled_at: at(5), active_state: 'active' },
    { unit: 'api.service', sampled_at: at(15), active_state: 'active' },
  ], at(0), at(20), 15);
  assert.equal(summary.sample_count, 2);
  assert.equal(summary.active_seconds, 10);
  assert.equal(summary.missing_seconds, 10);
});
