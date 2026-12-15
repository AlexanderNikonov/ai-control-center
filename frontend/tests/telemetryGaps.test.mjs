import assert from 'node:assert/strict';
import test from 'node:test';
import { withGapMarkers } from '../src/utils/telemetryGaps.mjs';

const point = (seconds, value) => [new Date(seconds * 1000).toISOString(), value];

test('marks a gap in a short series with one regular interval and one outage', () => {
  const result = withGapMarkers([point(0, 10), point(5, 12), point(100, 15)]);
  assert.equal(result.length, 4);
  assert.equal(result[2][1], null);
  assert.equal(Date.parse(result[2][0]), 52_500);
});

test('uses source cadence to detect a gap in a two-point history', () => {
  const result = withGapMarkers([point(0, 10), point(100, 15)], 5);
  assert.equal(result.length, 3);
  assert.equal(result[1][1], null);
});

test('does not split a measured line when the collector cadence is slower than its nominal interval', () => {
  const values = [point(0, 10), point(10, 12), point(20, 15), point(30, 14)];
  assert.deepEqual(withGapMarkers(values, 5), values);
});

test('does not split a sparse rollup line for one missing observation at its observed cadence', () => {
  const values = [point(0, 10), point(60, 12), point(180, 15), point(240, 14)];
  assert.deepEqual(withGapMarkers(values, 60), values);
});

test('does not turn a downsampled line into isolated points because of one short polling interval', () => {
  const values = [point(0, 10), point(5, 11), point(65, 12), point(125, 13), point(185, 14)];
  assert.deepEqual(withGapMarkers(values, 5), values);
});

test('uses the dominant median cadence when a history contains two valid sampling resolutions', () => {
  const values = [point(0, 10), point(300, 11), point(360, 12), point(660, 13), point(720, 14)];
  assert.deepEqual(withGapMarkers(values, 60), values);
});

test('still marks an outage against the dominant cadence in a mixed-resolution history', () => {
  const result = withGapMarkers([
    point(0, 10), point(60, 11), point(120, 12), point(180, 13), point(780, 14),
  ], 60);
  assert.equal(result.length, 6);
  assert.equal(result[4][1], null);
});

test('still marks a long outage after adapting to the observed cadence', () => {
  const result = withGapMarkers([point(0, 10), point(10, 12), point(20, 15), point(120, 14)], 5);
  assert.equal(result.length, 5);
  assert.equal(result[3][1], null);
});

test('does not insert markers for ordinary jitter or a complete regularly sampled series', () => {
  const values = [point(0, 1), point(5, 2), point(10.5, 3), point(15, 4)];
  assert.deepEqual(withGapMarkers(values), values);
});

test('preserves a backend-provided null gap without duplicating it', () => {
  const values = [point(0, 1), point(5, null), point(100, 3), point(105, 4)];
  assert.deepEqual(withGapMarkers(values), values);
});

test('sorts out-of-order samples before applying gap markers', () => {
  const result = withGapMarkers([point(100, 3), point(0, 1), point(5, 2)]);
  assert.deepEqual(result.map(([, value]) => value), [1, 2, null, 3]);
});
