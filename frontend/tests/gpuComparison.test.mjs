import test from 'node:test';
import assert from 'node:assert/strict';
import { buildGpuComparisonSeries } from '../src/utils/gpuComparison.mjs';

test('GPU comparison groups by UUID, sorts timestamps and preserves unavailable values', () => {
  const series = buildGpuComparisonSeries(
    [{ gpu_uuid: 'gpu-a', gpu_index: 0 }, { gpu_uuid: 'gpu-b', gpu_index: 1 }],
    {
      'gpu-a': { points: [
        { sampled_at: '2026-12-13T00:00:10Z', temperature_c: '40' },
        { sampled_at: '2026-12-13T00:00:00Z', temperature_c: null },
      ] },
      'gpu-b': { points: [{ sampled_at: '2026-12-13T00:00:05Z', temperature_c: 55 }] },
    },
    'temperature_c',
  );

  assert.deepEqual(series.map(item => item.name), ['GPU 0', 'GPU 1']);
  assert.deepEqual(series[0].values, [['2026-12-13T00:00:00Z', null], ['2026-12-13T00:00:10Z', 40]]);
  assert.deepEqual(series[1].values, [['2026-12-13T00:00:05Z', 55]]);
  assert.notEqual(series[0].color, series[1].color);
});

test('GPU comparison converts bytes only when a finite measurement exists', () => {
  const series = buildGpuComparisonSeries(
    [{ gpu_uuid: 'gpu-a', gpu_index: 2 }],
    { 'gpu-a': { points: [
      { sampled_at: '2026-12-13T00:00:00Z', memory_used_bytes: 3 * 1024 ** 3 },
      { sampled_at: '2026-12-13T00:00:05Z', memory_used_bytes: 'unknown' },
    ] } },
    'memory_used_bytes',
    1024 ** 3,
    { 'gpu-a': 'Верхний ряд · GPU 2' },
  );
  assert.equal(series[0].name, 'Верхний ряд · GPU 2');
  assert.deepEqual(series[0].values, [['2026-12-13T00:00:00Z', 3], ['2026-12-13T00:00:05Z', null]]);
});

test('GPU comparison preserves measured PCIe generation and negotiated lane width', () => {
  const devices = [{ gpu_uuid: 'gpu-a', gpu_index: 0 }, { gpu_uuid: 'gpu-b', gpu_index: 1 }];
  const histories = {
    'gpu-a': { points: [{ sampled_at: '2026-12-13T00:00:00Z', pcie_generation_current: 1, pcie_width_current: 1 }] },
    'gpu-b': { points: [{ sampled_at: '2026-12-13T00:00:00Z', pcie_generation_current: 2, pcie_width_current: null }] },
  };
  assert.deepEqual(buildGpuComparisonSeries(devices, histories, 'pcie_generation_current').map(series => series.values[0][1]), [1, 2]);
  assert.deepEqual(buildGpuComparisonSeries(devices, histories, 'pcie_width_current').map(series => series.values[0][1]), [1, null]);
});

test('missing history produces an empty device series without borrowing another UUID', () => {
  const series = buildGpuComparisonSeries(
    [{ gpu_uuid: 'gpu-a', gpu_index: 0 }, { gpu_uuid: 'gpu-b', gpu_index: 1 }],
    { 'gpu-a': { points: [{ sampled_at: '2026-12-13T00:00:00Z', power_usage_watts: 90 }] } },
    'power_usage_watts',
  );
  assert.deepEqual(series[0].values, [['2026-12-13T00:00:00Z', 90]]);
  assert.deepEqual(series[1].values, []);
});
