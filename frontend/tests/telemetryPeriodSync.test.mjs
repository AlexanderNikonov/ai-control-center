import test from 'node:test';
import assert from 'node:assert/strict';
import { publishTelemetryPeriod, sharedTelemetryPeriodEvent } from '../src/utils/telemetryPeriodSync.mjs';

function fixture() {
  const values = new Map();
  const target = new EventTarget();
  return { values, target, storage: { setItem: (key, value) => values.set(key, value) } };
}

test('stores a normalized global period and broadcasts it to the active history page', () => {
  const state = fixture();
  const start = new Date('2026-12-13T00:00:00.000Z');
  const end = new Date('2026-12-13T01:00:00.000Z');
  let observed;
  state.target.addEventListener(sharedTelemetryPeriodEvent, event => { observed = event.detail; });

  const detail = publishTelemetryPeriod({ period: 'custom', from: start, to: end }, state.storage, state.target, 'telemetry_energy_period');

  assert.deepEqual(detail, { period: 'custom', from: start.toISOString(), to: end.toISOString(), source: 'telemetry_energy_period' });
  assert.deepEqual(observed, detail);
  assert.equal(state.values.get('telemetry_global_period'), 'custom');
  assert.equal(state.values.get('telemetry_global_from'), start.toISOString());
  assert.equal(state.values.get('telemetry_global_to'), end.toISOString());
});

test('rejects reversed and invalid ranges before persisting or dispatching', () => {
  const state = fixture();
  assert.throws(() => publishTelemetryPeriod({ period: 'custom', from: new Date('invalid'), to: new Date() }, state.storage, state.target), /Invalid telemetry time range/);
  assert.throws(() => publishTelemetryPeriod({ period: 'custom', from: new Date('2026-12-13T01:00:00Z'), to: new Date('2026-12-13T00:00:00Z') }, state.storage, state.target), /Invalid telemetry time range/);
  assert.equal(state.values.size, 0);
});
