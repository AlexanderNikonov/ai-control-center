import assert from 'node:assert/strict';
import test from 'node:test';
import { telemetryYAxisBounds } from '../src/utils/telemetryYAxis.mjs';

const line = (values) => ({ values: values.map((value, index) => [`2026-12-14T00:${String(index).padStart(2, '0')}:00.000Z`, value]) });

test('adds a small unlabeled axis margin for a measured zero line beside positive readings', () => {
  const result = telemetryYAxisBounds([line([0, 0, 0]), line([0, 2, 4])], 0, undefined);
  assert.deepEqual(result, { min: -0.16, max: undefined, zeroHeadroom: true });
});

test('centers a zero-only line so it does not coincide with the chart border', () => {
  assert.deepEqual(telemetryYAxisBounds([line([0, 0, 0])], 0, undefined), {
    min: -1,
    max: 1,
    zeroHeadroom: true,
  });
});

test('does not alter axes when there is no flat measured zero series', () => {
  assert.deepEqual(telemetryYAxisBounds([line([0, 1, 2])], 0, 100), {
    min: 0,
    max: 100,
    zeroHeadroom: false,
  });
  assert.deepEqual(telemetryYAxisBounds([line([null, null])], 0, undefined), {
    min: 0,
    max: undefined,
    zeroHeadroom: false,
  });
});

test('keeps an explicit lower bound above zero unchanged', () => {
  assert.deepEqual(telemetryYAxisBounds([line([0, 0])], 5, 20), {
    min: 5,
    max: 20,
    zeroHeadroom: false,
  });
});
