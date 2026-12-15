import test from 'node:test';
import assert from 'node:assert/strict';
import { buildGpuPstateHistory } from '../src/utils/gpuPstateHistory.mjs';

test('rollup P-State observations are sorted, normalized and shown as bucket shares', () => {
  const result = buildGpuPstateHistory([{
    sampled_at: '2026-12-13T00:15:00Z', pstate_observations: { p8: 8, p0: 2 }, pstate_observation_count: 10,
  }]);
  assert.deepEqual(result, [{
    sampledAt: '2026-12-13T00:15:00Z', total: 10,
    states: [{ name: 'P0', count: 2, percent: 20 }, { name: 'P8', count: 8, percent: 80 }],
  }]);
});

test('raw P-State values remain individual observations and unavailable samples stay absent', () => {
  const result = buildGpuPstateHistory([
    { sampled_at: '2026-12-13T00:00:15Z', pstate: 'P8' },
    { sampled_at: '2026-12-13T00:00:00Z', pstate: 'P0' },
    { sampled_at: '2026-12-13T00:00:30Z', pstate: null },
  ]);
  assert.deepEqual(result.map((bucket) => [bucket.sampledAt, bucket.states[0].name]), [
    ['2026-12-13T00:00:00Z', 'P0'], ['2026-12-13T00:00:15Z', 'P8'],
  ]);
});
