import test from 'node:test';
import assert from 'node:assert/strict';
import { observedGpuProcessDurationSeconds } from '../src/utils/gpuProcessDuration.mjs';

test('uses last GPU observation for an active lifecycle', () => {
  assert.equal(observedGpuProcessDurationSeconds({
    first_seen_at: '2026-12-13T10:00:00Z', last_seen_at: '2026-12-13T10:00:12Z', ended_observed_at: null,
  }), 12);
});

test('uses observed end and never claims the exact OS process exit time', () => {
  assert.equal(observedGpuProcessDurationSeconds({
    first_seen_at: '2026-12-13T10:00:00Z', last_seen_at: '2026-12-13T10:00:10Z', ended_observed_at: '2026-12-13T10:00:10Z',
  }), 10);
});

test('returns unavailable for missing, invalid, or reversed timestamps', () => {
  assert.equal(observedGpuProcessDurationSeconds({ first_seen_at: '2026-12-13T10:00:00Z' }), null);
  assert.equal(observedGpuProcessDurationSeconds({ first_seen_at: 'bad', last_seen_at: '2026-12-13T10:00:10Z' }), null);
  assert.equal(observedGpuProcessDurationSeconds({ first_seen_at: '2026-12-13T10:00:10Z', last_seen_at: '2026-12-13T10:00:00Z' }), null);
});
