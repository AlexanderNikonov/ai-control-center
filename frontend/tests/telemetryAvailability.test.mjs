import test from 'node:test';
import assert from 'node:assert/strict';
import { summarizeTelemetryAvailability } from '../src/utils/telemetryAvailability.mjs';

test('reports the latest actual measurement and no gaps for normal cadence', () => {
  const result = summarizeTelemetryAvailability([
    { values: [['2026-12-13T10:00:00Z', 2], ['2026-12-13T10:00:05Z', 3]] },
  ], 5);
  assert.deepEqual(result, { latestMeasuredAt: '2026-12-13T10:00:05.000Z', gapCount: 0 });
});

test('counts a missing cadence interval and an explicit null span once each', () => {
  const result = summarizeTelemetryAvailability([
    { values: [['2026-12-13T10:00:00Z', 2], ['2026-12-13T10:00:20Z', 3], ['2026-12-13T10:00:25Z', null], ['2026-12-13T10:00:30Z', null], ['2026-12-13T10:00:35Z', 4]] },
  ], 5);
  assert.deepEqual(result, { latestMeasuredAt: '2026-12-13T10:00:35.000Z', gapCount: 2 });
});

test('matches chart gap tolerance for one missed observation at slower rollup cadence', () => {
  const result = summarizeTelemetryAvailability([
    { values: [['2026-12-13T10:00:00Z', 2], ['2026-12-13T10:01:00Z', 3], ['2026-12-13T10:03:00Z', 4], ['2026-12-13T10:04:00Z', 5]] },
  ], 60);
  assert.deepEqual(result, { latestMeasuredAt: '2026-12-13T10:04:00.000Z', gapCount: 0 });
});

test('does not report every rollup point as a gap after one short poll interval', () => {
  const result = summarizeTelemetryAvailability([
    { values: [['2026-12-13T10:00:00Z', 2], ['2026-12-13T10:00:05Z', 3], ['2026-12-13T10:01:05Z', 4], ['2026-12-13T10:02:05Z', 5], ['2026-12-13T10:03:05Z', 6]] },
  ], 5);
  assert.deepEqual(result, { latestMeasuredAt: '2026-12-13T10:03:05.000Z', gapCount: 0 });
});

test('sorts input timestamps and ignores null-only series and invalid timestamps', () => {
  const result = summarizeTelemetryAvailability([
    { values: [['not-a-date', 7], ['2026-12-13T10:00:10Z', 2], ['2026-12-13T10:00:00Z', 1]] },
    { values: [['2026-12-13T10:00:20Z', null]] },
  ], 5);
  assert.deepEqual(result, { latestMeasuredAt: '2026-12-13T10:00:10.000Z', gapCount: 0 });
});

test('returns no availability for empty series', () => {
  assert.deepEqual(summarizeTelemetryAvailability([], 5), { latestMeasuredAt: null, gapCount: 0 });
});
