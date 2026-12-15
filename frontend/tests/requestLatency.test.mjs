import test from 'node:test';
import assert from 'node:assert/strict';
import { makeRequestLatencySeries, makeRequestVolumeSeries } from '../src/utils/requestLatency.mjs';

test('request latency series are ordered and preserve unavailable measurements as gaps', () => {
  const series = makeRequestLatencySeries([
    { bucket_at: '2026-12-13T10:01:00Z', first_output_avg_ms: null, duration_avg_ms: '2300' },
    { bucket_at: '2026-12-13T10:00:00Z', first_output_avg_ms: 410, duration_avg_ms: null },
    { bucket_at: 'invalid', first_output_avg_ms: 0, duration_avg_ms: 0 },
  ]);

  assert.equal(series.length, 2);
  assert.deepEqual(series[0].values, [
    ['2026-12-13T10:00:00Z', 410],
    ['2026-12-13T10:01:00Z', null],
  ]);
  assert.deepEqual(series[1].values, [
    ['2026-12-13T10:00:00Z', null],
    ['2026-12-13T10:01:00Z', 2300],
  ]);
});

test('empty request latency history returns empty lines rather than fabricated zeros', () => {
  assert.deepEqual(makeRequestLatencySeries(), [
    { name: 'До первого вывода (после GPU-слота)', color: '#58a6ff', values: [] },
    { name: 'Полная длительность (после GPU-слота)', color: '#b28be8', values: [] },
  ]);
});

test('request volume history preserves measured zero errors and null counters as gaps', () => {
  const series = makeRequestVolumeSeries([
    { bucket_at: '2026-12-13T10:00:00Z', sample_count: 3, error_count: 0 },
    { bucket_at: '2026-12-13T10:01:00Z', sample_count: '2', error_count: '1' },
  ]);

  assert.deepEqual(series[0].values, [
    ['2026-12-13T10:00:00Z', 3],
    ['2026-12-13T10:01:00Z', 2],
  ]);
  assert.deepEqual(series[1].values, [
    ['2026-12-13T10:00:00Z', 0],
    ['2026-12-13T10:01:00Z', 1],
  ]);
});
