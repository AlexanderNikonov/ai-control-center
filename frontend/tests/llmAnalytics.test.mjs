import test from 'node:test';
import assert from 'node:assert/strict';
import { activeSlotContextPercent, normalizeModelSelection, normalizeTelemetryTimestamp } from '../src/utils/llmAnalytics.mjs';

test('computes context only for exactly one active slot with measured values', () => {
  assert.equal(activeSlotContextPercent('1', '16384', '8192'), 50);
  assert.equal(activeSlotContextPercent(1, 16384, 20000), 100);
  assert.equal(activeSlotContextPercent(2, 16384, 8192), null);
  assert.equal(activeSlotContextPercent(0, 16384, 0), null);
  assert.equal(activeSlotContextPercent(1, 0, 10), null);
  assert.equal(activeSlotContextPercent(1, 16384, null), null);
});

test('normalizes SQL UTC timestamps and keeps explicit timezone offsets', () => {
  assert.equal(normalizeTelemetryTimestamp('2026-12-13 10:00:00'), '2026-12-13T10:00:00.000Z');
  assert.equal(normalizeTelemetryTimestamp('2026-12-13T13:00:00+03:00'), '2026-12-13T10:00:00.000Z');
  assert.equal(normalizeTelemetryTimestamp('not-a-date'), '');
  assert.equal(normalizeTelemetryTimestamp(null), '');
});

test('preserves an intentionally empty model selection and filters stale IDs', () => {
  const available = ['model-a', 'model-b', 'model-c'];
  assert.deepEqual(normalizeModelSelection([], available, ['model-a']), []);
  assert.deepEqual(normalizeModelSelection(['model-a', 'removed', 'model-a', 'model-c'], available, []), ['model-a', 'model-c']);
  assert.deepEqual(normalizeModelSelection(null, available, ['model-b', 'removed']), ['model-b']);
  assert.deepEqual(normalizeModelSelection(['model-a', 'model-b', 'model-c'], available, [], 2), ['model-a', 'model-b']);
});
