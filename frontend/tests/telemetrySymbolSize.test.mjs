import test from 'node:test';
import assert from 'node:assert/strict';
import { telemetrySymbolSize } from '../src/utils/telemetrySymbolSize.mjs';

test('isolated measured points split by gaps stay visible even when the series has many samples', () => {
  const values = [
    ['2026-12-14T10:00:00.000Z', 2],
    ['2026-12-14T10:00:05.000Z', null],
    ['2026-12-14T10:01:00.000Z', 3],
    ['2026-12-14T10:01:05.000Z', null],
    ['2026-12-14T10:02:00.000Z', 4],
    ['2026-12-14T10:02:05.000Z', null],
    ['2026-12-14T10:03:00.000Z', 5],
  ];

  assert.deepEqual(values.map((_, index) => telemetrySymbolSize(values, index)), [5, 0, 5, 0, 5, 0, 5]);
});

test('continuous series keeps endpoint markers while interior samples form a line', () => {
  const values = [
    ['2026-12-14T10:00:00.000Z', 2],
    ['2026-12-14T10:00:05.000Z', 3],
    ['2026-12-14T10:00:10.000Z', 4],
    ['2026-12-14T10:00:15.000Z', 5],
  ];

  assert.deepEqual(values.map((_, index) => telemetrySymbolSize(values, index)), [5, 0, 0, 5]);
});

test('null and invalid points never receive symbols', () => {
  const values = [
    ['2026-12-14T10:00:00.000Z', null],
    ['2026-12-14T10:00:05.000Z', Number.NaN],
  ];

  assert.deepEqual(values.map((_, index) => telemetrySymbolSize(values, index)), [0, 0]);
  assert.equal(telemetrySymbolSize(values, -1), 0);
  assert.equal(telemetrySymbolSize(values, 3), 0);
});
