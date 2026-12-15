import test from 'node:test';
import assert from 'node:assert/strict';
import { normalizeTelemetryChartData } from '../src/utils/normalizeTelemetryChartData.mjs';

test('normalizes valid timestamps and drops invalid samples and events with counts', () => {
  const result = normalizeTelemetryChartData([
    { name: 'GPU', color: '#123456', values: [['2026-12-14 08:00:00', 42], ['2026-12-14T08:00:03+00:00', 43], ['not-a-date', 50], ['2026-02-31T08:00:05Z', 43], ['2026-12-14T08:00:05Z', Number.NaN], ['2026-12-14T08:00:10Z', null]] },
  ], [
    { at: '2026-12-14 08:00:00', label: 'ready', color: '#123456' },
    { at: 'bad-date', label: 'bad', color: '#123456' },
  ]);

  assert.deepEqual(result.series[0].values, [
    ['2026-12-14T08:00:00.000Z', 42],
    ['2026-12-14T08:00:03.000Z', 43],
    ['2026-12-14T08:00:10.000Z', null],
  ]);
  assert.deepEqual(result.events.map(event => event.at), ['2026-12-14T08:00:00.000Z']);
  assert.equal(result.invalidPointCount, 3);
  assert.equal(result.invalidEventCount, 1);
});

test('retains empty series and explicit measurement gaps', () => {
  const result = normalizeTelemetryChartData([
    { name: 'GPU', color: '#123456', values: [['2026-12-14T08:00:00Z', null]] },
    { name: 'CPU', color: '#654321', values: [] },
  ]);
  assert.equal(result.series.length, 2);
  assert.deepEqual(result.series[0].values, [['2026-12-14T08:00:00.000Z', null]]);
  assert.equal(result.invalidPointCount, 0);
});
