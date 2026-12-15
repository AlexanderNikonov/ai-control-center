import test from 'node:test';
import assert from 'node:assert/strict';
import { blockIoRateSeries } from '../src/utils/blockIoRates.mjs';

const metrics = [
  { field: 'read_bytes_total', label: 'Чтение', color: '#1' , transform: value => value / 1024 ** 2 },
  { field: 'read_operations_total', label: 'IOPS', color: '#2', transform: value => value },
  { field: 'io_time_ms_total', label: 'I/O time', color: '#3', transform: value => value / 10 },
];

test('raw block counters produce throughput, IOPS and measured I/O time share', () => {
  const rows = [
    { device_name: 'nvme0n1', sampled_at: '2026-12-13T10:00:00Z', read_bytes_total: 0, read_operations_total: 0, io_time_ms_total: 0 },
    { device_name: 'nvme0n1', sampled_at: '2026-12-13T10:00:05Z', read_bytes_total: 5 * 1024 ** 2, read_operations_total: 50, io_time_ms_total: 2500 },
  ];
  const series = blockIoRateSeries(rows, metrics, 5);
  assert.deepEqual(series[0].values[1], ['2026-12-13T10:00:05Z', 1]);
  assert.deepEqual(series[1].values[1], ['2026-12-13T10:00:05Z', 10]);
  assert.deepEqual(series[2].values[1], ['2026-12-13T10:00:05Z', 50]);
});

test('counter reset and long data gaps remain chart gaps', () => {
  const rows = [
    { device_name: 'sda', sampled_at: '2026-12-13T10:00:00Z', read_bytes_total: 100 },
    { device_name: 'sda', sampled_at: '2026-12-13T10:00:05Z', read_bytes_total: 0 },
    { device_name: 'sda', sampled_at: '2026-12-13T10:01:00Z', read_bytes_total: 500 },
  ];
  const [series] = blockIoRateSeries(rows, [{ ...metrics[0] }], 5);
  assert.equal(series.values[1][1], null);
  assert.equal(series.values[2][1], null);
});

test('rollup counter delta is divided by its measured bucket and reset buckets are gaps', () => {
  const rows = [
    { device_name: 'sdb', sampled_at: '2026-12-13T10:00:00Z', bucket_seconds: 900, read_operations_total: 9000, read_operations_total_delta: 4500, read_operations_total_counter_resets: 0 },
    { device_name: 'sdb', sampled_at: '2026-12-13T10:15:00Z', bucket_seconds: 900, read_operations_total: 13500, read_operations_total_delta: 900, read_operations_total_counter_resets: 1 },
  ];
  const [series] = blockIoRateSeries(rows, [{ field: 'read_operations_total', label: 'IOPS', color: '#1', transform: value => value }]);
  assert.deepEqual(series.values, [['2026-12-13T10:00:00Z', 5], ['2026-12-13T10:15:00Z', null]]);
});
