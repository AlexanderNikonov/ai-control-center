import test from 'node:test';
import assert from 'node:assert/strict';
import { chartPointTimestamp } from '../src/utils/chartPointTimestamp.mjs';

test('reads an ISO timestamp from an ECharts tuple', () => {
  assert.equal(chartPointTimestamp({ value: ['2026-12-13T10:00:00Z', 42] }), '2026-12-13T10:00:00.000Z');
});

test('normalizes a numeric epoch from the data tuple', () => {
  assert.equal(chartPointTimestamp({ data: [Date.parse('2026-12-13T10:00:00Z'), 42] }), '2026-12-13T10:00:00.000Z');
});

test('rejects malformed or non-timestamp click values', () => {
  assert.equal(chartPointTimestamp({ value: ['invalid', 42] }), null);
  assert.equal(chartPointTimestamp({ value: 42 }), null);
  assert.equal(chartPointTimestamp(null), null);
});
