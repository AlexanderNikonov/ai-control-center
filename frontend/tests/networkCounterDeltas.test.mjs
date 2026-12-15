import test from 'node:test';
import assert from 'node:assert/strict';
import { networkCounterDeltaSeries } from '../src/utils/networkCounterDeltas.mjs';

const metrics = [
  { field: 'rx_errors_total', label: 'RX ошибки', color: '#f00' },
  { field: 'tx_dropped_total', label: 'TX потери', color: '#00f' },
];

test('raw interface counters become observed deltas and never cross interfaces', () => {
  const series = networkCounterDeltaSeries([
    { interface_name: 'eth1', sampled_at: '2026-12-13T00:00:05Z', rx_errors_total: 9, tx_dropped_total: 20 },
    { interface_name: 'eth0', sampled_at: '2026-12-13T00:00:05Z', rx_errors_total: 105, tx_dropped_total: 202 },
    { interface_name: 'eth0', sampled_at: '2026-12-13T00:00:00Z', rx_errors_total: 100, tx_dropped_total: 200 },
    { interface_name: 'eth1', sampled_at: '2026-12-13T00:00:00Z', rx_errors_total: 8, tx_dropped_total: 18 },
  ], metrics);

  assert.deepEqual(series.find(row => row.name === 'eth0 · RX ошибки').values, [
    ['2026-12-13T00:00:00Z', null], ['2026-12-13T00:00:05Z', 5],
  ]);
  assert.deepEqual(series.find(row => row.name === 'eth1 · TX потери').values, [
    ['2026-12-13T00:00:00Z', null], ['2026-12-13T00:00:05Z', 2],
  ]);
});

test('rollup deltas preserve resets as gaps and accept measured zero deltas', () => {
  const series = networkCounterDeltaSeries([
    { interface_name: 'eth0', sampled_at: '2026-12-13T00:00:00Z', rx_errors_total: 8,
      rx_errors_total_delta: 4, rx_errors_total_counter_resets: 0 },
    { interface_name: 'eth0', sampled_at: '2026-12-13T00:01:00Z', rx_errors_total: 1,
      rx_errors_total_delta: null, rx_errors_total_counter_resets: 1 },
    { interface_name: 'eth0', sampled_at: '2026-12-13T00:02:00Z', rx_errors_total: 1,
      rx_errors_total_delta: 0, rx_errors_total_counter_resets: 0 },
  ], [metrics[0]]);

  assert.deepEqual(series[0].values, [
    ['2026-12-13T00:00:00Z', 4], ['2026-12-13T00:01:00Z', null], ['2026-12-13T00:02:00Z', 0],
  ]);
});

test('missing counters do not turn into zero or bridge an unavailable sample', () => {
  const series = networkCounterDeltaSeries([
    { interface_name: 'eth0', sampled_at: '2026-12-13T00:00:00Z', rx_errors_total: 10 },
    { interface_name: 'eth0', sampled_at: '2026-12-13T00:00:05Z', rx_errors_total: null },
    { interface_name: 'eth0', sampled_at: '2026-12-13T00:00:10Z', rx_errors_total: 12 },
  ], [metrics[0]]);

  assert.deepEqual(series[0].values, [
    ['2026-12-13T00:00:00Z', null], ['2026-12-13T00:00:05Z', null], ['2026-12-13T00:00:10Z', null],
  ]);
});
