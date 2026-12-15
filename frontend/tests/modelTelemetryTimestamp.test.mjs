import test from 'node:test';
import assert from 'node:assert/strict';
import { normalizeModelTelemetryTimestamp } from '../src/utils/modelTelemetryTimestamp.mjs';

test('normalizes database UTC timestamps with fractional seconds', () => {
  assert.equal(normalizeModelTelemetryTimestamp('2026-12-14 05:10:33.123456'), '2026-12-14T05:10:33.123Z');
});

test('respects explicit timezone offsets', () => {
  assert.equal(normalizeModelTelemetryTimestamp('2026-12-14T08:10:33+03:00'), '2026-12-14T05:10:33.000Z');
  // Laravel rollup history uses this exact ISO shape. Do not append another Z.
  assert.equal(normalizeModelTelemetryTimestamp('2026-12-14T05:10:33+00:00'), '2026-12-14T05:10:33.000Z');
});

test('returns null for invalid or missing timestamps instead of throwing', () => {
  assert.equal(normalizeModelTelemetryTimestamp('not-a-date'), null);
  assert.equal(normalizeModelTelemetryTimestamp('2026-02-31 12:00:00'), null);
  assert.equal(normalizeModelTelemetryTimestamp('999999-01-01T00:00:00Z'), null);
  assert.equal(normalizeModelTelemetryTimestamp(''), null);
  assert.equal(normalizeModelTelemetryTimestamp(null), null);
});
