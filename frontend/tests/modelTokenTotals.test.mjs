import test from 'node:test';
import assert from 'node:assert/strict';
import { sumModelTokenDeltas } from '../src/utils/modelTokenTotals.mjs';

const from = Date.parse('2026-12-13T00:00:00Z');
const to = Date.parse('2026-12-13T00:01:00Z');

test('raw token totals use adjacent monotonic counters and reject resets and long gaps', () => {
  const result = sumModelTokenDeltas([
    { sampled_at: '2026-12-13T00:00:00Z', prompt_tokens_total: 100 },
    { sampled_at: '2026-12-13T00:00:15Z', prompt_tokens_total: 130 },
    { sampled_at: '2026-12-13T00:00:30Z', prompt_tokens_total: 160 },
    { sampled_at: '2026-12-13T00:01:00Z', prompt_tokens_total: 10 },
    { sampled_at: '2026-12-13T00:02:00Z', prompt_tokens_total: 90 },
  ], 'prompt_tokens_total', 'raw', from, to, 15);
  assert.deepEqual(result, { tokens: 60, coverage_seconds: 30, intervals: 2, missing_intervals: 1 });
});

test('rollup token totals include complete in-range buckets and exclude reset or partial buckets', () => {
  const result = sumModelTokenDeltas([
    { sampled_at: '2026-12-13T00:00:00Z', bucket_seconds: 15, decode_tokens_total_delta: 25, decode_tokens_total_counter_resets: 0 },
    { sampled_at: '2026-12-13T00:00:15Z', bucket_seconds: 15, decode_tokens_total_delta: null, decode_tokens_total_counter_resets: 1 },
    { sampled_at: '2026-12-13T00:00:45Z', bucket_seconds: 30, decode_tokens_total_delta: 90, decode_tokens_total_counter_resets: 0 },
    { sampled_at: '2026-12-13T00:01:00Z', bucket_seconds: 15, decode_tokens_total_delta: 15, decode_tokens_total_counter_resets: 0 },
  ], 'decode_tokens_total', 'rollup', from, to, 15);
  assert.deepEqual(result, { tokens: 25, coverage_seconds: 15, intervals: 1, missing_intervals: 1 });
});

test('token totals stay unavailable without measured intervals', () => {
  assert.deepEqual(sumModelTokenDeltas([], 'decode_tokens_total', 'raw', from, to), {
    tokens: null, coverage_seconds: 0, intervals: 0, missing_intervals: 0,
  });
});

test('raw token totals exclude a counter interval that crosses the UTC-day boundary', () => {
  const result = sumModelTokenDeltas([
    { sampled_at: '2026-12-12T23:59:55Z', decode_tokens_total: 400 },
    { sampled_at: '2026-12-13T00:00:10Z', decode_tokens_total: 430 },
  ], 'decode_tokens_total', 'raw', from, to, 15);
  assert.deepEqual(result, { tokens: null, coverage_seconds: 0, intervals: 0, missing_intervals: 1 });
});
