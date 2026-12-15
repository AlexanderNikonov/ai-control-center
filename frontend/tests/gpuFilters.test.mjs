import assert from 'node:assert/strict';
import test from 'node:test';
import { defaultGpuFilters, normalizeGpuFilters, readGpuFilters, writeGpuFilters } from '../src/utils/gpuFilters.mjs';

test('normalizes valid GPU view and comparison preferences', () => {
  assert.deepEqual(normalizeGpuFilters({
    search: ' P104 ', activity: 'active', sort: 'temperature', view: 'table',
    selected_uuids: ['GPU-a', 'GPU-b'], compare_open: true, heatmap_metric: 'memory', heatmap_period: '24h', extra: 'ignored',
  }), {
    search: 'P104', activity: 'active', sort: 'temperature', view: 'table',
    selected_uuids: ['GPU-a', 'GPU-b'], compare_open: true, heatmap_metric: 'memory', heatmap_period: '24h',
  });
});

test('drops unsupported enums, unsafe UUIDs, control characters, and impossible comparison state', () => {
  assert.deepEqual(normalizeGpuFilters({ search: 'x\nsecret', activity: 'root', sort: 'shell', view: 'wide', selected_uuids: ['../x', 'GPU-a', 'GPU-a'], compare_open: true, heatmap_metric: 'raw', heatmap_period: 'forever' }), {
    ...defaultGpuFilters, selected_uuids: ['GPU-a'],
  });
});

test('local fallback is bounded by the current user key and tolerates broken storage', () => {
  const values = new Map();
  const storage = { getItem: key => values.get(key) ?? null, setItem: (key, value) => values.set(key, value) };
  assert.equal(writeGpuFilters(storage, 'gpu:1', { activity: 'idle' }), true);
  assert.equal(readGpuFilters(storage, 'gpu:1').activity, 'idle');
  assert.equal(readGpuFilters(storage, 'gpu:2'), null);
  assert.equal(readGpuFilters({ getItem: () => '{' }, 'gpu:1'), null);
  assert.equal(writeGpuFilters({ setItem: () => { throw new Error('quota'); } }, 'gpu:1', {}), false);
});
