import test from 'node:test';
import assert from 'node:assert/strict';
import { diskLatencySeries } from '../src/utils/diskLatency.mjs';

const at = seconds => new Date(Date.UTC(2026, 11, 13, 0, 0, seconds)).toISOString();
const row = (seconds, readOps, readMs, writeOps, writeMs) => ({
  device_name: 'nvme0n1', sampled_at: at(seconds),
  read_operations_total: readOps, read_time_ms_total: readMs,
  write_operations_total: writeOps, write_time_ms_total: writeMs,
});

test('calculates read and write service time from counter deltas', () => {
  const series = diskLatencySeries([row(0, 100, 400, 50, 500), row(5, 120, 460, 60, 560)]);
  assert.deepEqual(series[0].values[1], [at(5), 3]);
  assert.deepEqual(series[1].values[1], [at(5), 6]);
});

test('keeps gaps on resets, zero operations, and stale intervals', () => {
  const series = diskLatencySeries([
    row(0, 100, 400, 50, 500),
    row(5, 90, 410, 50, 500),
    row(10, 90, 410, 50, 500),
    row(300, 120, 460, 60, 560),
  ]);
  assert.equal(series[0].values[1][1], null);
  assert.equal(series[0].values[2][1], null);
  assert.equal(series[0].values[3][1], null);
});

test('uses rollup counter deltas when available and respects rollup resets', () => {
  const series = diskLatencySeries([{
    device_name: 'nvme0n1', sampled_at: at(0),
    read_operations_total_delta: 25, read_time_ms_total_delta: 100,
    write_operations_total_delta: 0, write_time_ms_total_delta: 0,
  }, {
    device_name: 'nvme0n1', sampled_at: at(5),
    read_operations_total_delta: 25, read_time_ms_total_delta: 125,
    read_operations_total_counter_resets: 1,
    write_operations_total_delta: 0, write_time_ms_total_delta: 0,
  }]);
  assert.deepEqual(series[0].values.map(point => point[1]), [4, null]);
  assert.deepEqual(series[1].values.map(point => point[1]), [null, null]);
});
