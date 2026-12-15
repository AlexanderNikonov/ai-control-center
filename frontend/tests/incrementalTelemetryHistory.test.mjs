import test from 'node:test';
import assert from 'node:assert/strict';
import { mergeTelemetryHistoryRows, nextTelemetryHistoryFrom } from '../src/utils/incrementalTelemetryHistory.mjs';

const start = new Date('2026-12-14T06:00:00Z');

test('incremental query overlaps the latest observation and stays inside the live window', () => {
  const rows = [
    { sampled_at: '2026-12-14 06:00:10', cpu: 10 },
    { sampled_at: '2026-12-14 06:00:30', cpu: 20 },
  ];
  assert.equal(nextTelemetryHistoryFrom(rows, start, 10).toISOString(), '2026-12-14T06:00:20.000Z');
  assert.equal(nextTelemetryHistoryFrom([], start).toISOString(), start.toISOString());
});

test('merges by normalized timestamp and entity, preferring refreshed overlapping observations', () => {
  const existing = [
    { sampled_at: '2026-12-14 06:00:10', interface_name: 'enp2s0', rx: 100 },
    { sampled_at: '2026-12-14 06:00:10', interface_name: 'wlan0', rx: 50 },
  ];
  const incoming = [
    { sampled_at: '2026-12-14T06:00:10Z', interface_name: 'enp2s0', rx: 120 },
    { sampled_at: '2026-12-14 06:00:20', interface_name: 'enp2s0', rx: 140 },
  ];
  assert.deepEqual(mergeTelemetryHistoryRows(existing, incoming, start, ['interface_name']), [
    incoming[0], existing[1], incoming[1],
  ]);
});

test('prunes points outside the rolling window, skips invalid dates, and bounds memory', () => {
  const rows = [
    { sampled_at: '2026-12-14 05:59:59', core_index: 0 },
    { sampled_at: 'not-a-date', core_index: 0 },
    ...Array.from({ length: 5 }, (_, i) => ({ sampled_at: `2026-12-14 06:00:0${i}`, core_index: 0 })),
  ];
  assert.equal(mergeTelemetryHistoryRows([], rows, start, ['core_index'], 3).length, 3);
  assert.deepEqual(mergeTelemetryHistoryRows([], rows, start, ['core_index']).map(row => row.sampled_at), [
    '2026-12-14 06:00:00', '2026-12-14 06:00:01', '2026-12-14 06:00:02', '2026-12-14 06:00:03', '2026-12-14 06:00:04',
  ]);
});

test('supports aggregated APIs that label their time coordinate bucket_at', () => {
  const buckets = [{ bucket_at: '2026-12-14 06:00:00', count: 2 }];
  assert.equal(nextTelemetryHistoryFrom(buckets, start, 300, 'bucket_at').toISOString(), start.toISOString());
  assert.deepEqual(mergeTelemetryHistoryRows([], buckets, start, [], 5000, 'bucket_at'), buckets);
});
