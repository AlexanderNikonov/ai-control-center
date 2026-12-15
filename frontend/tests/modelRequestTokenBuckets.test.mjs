import test from 'node:test';
import assert from 'node:assert/strict';
import { normalizeModelRequestTokenBuckets } from '../src/utils/modelRequestTokenBuckets.mjs';

test('normalizes valid request bucket timestamps and preserves bucket fields', () => {
  const result = normalizeModelRequestTokenBuckets([
    { bucket_at: '2026-12-14 05:10:33', prompt_tokens: 120, completion_tokens: 35 },
    { bucket_at: '2026-12-14T08:10:00+03:00', prompt_tokens: 50, completion_tokens: 10 },
  ]);
  assert.equal(result.invalidCount, 0);
  assert.deepEqual(result.buckets, [
    { bucket_at: '2026-12-14T05:10:33.000Z', prompt_tokens: 120, completion_tokens: 35 },
    { bucket_at: '2026-12-14T05:10:00.000Z', prompt_tokens: 50, completion_tokens: 10 },
  ]);
});

test('drops malformed timestamps and reports omitted chart points', () => {
  const result = normalizeModelRequestTokenBuckets([
    { bucket_at: '2026-12-14 05:10:00', prompt_tokens: 10 },
    { bucket_at: 'not-a-date', prompt_tokens: 20 },
    { bucket_at: '2026-02-31 12:00:00', prompt_tokens: 30 },
    { bucket_at: null, prompt_tokens: 40 },
    null,
  ]);
  assert.equal(result.invalidCount, 4);
  assert.deepEqual(result.buckets, [
    { bucket_at: '2026-12-14T05:10:00.000Z', prompt_tokens: 10 },
  ]);
});

test('treats a non-array response as an empty series', () => {
  assert.deepEqual(normalizeModelRequestTokenBuckets(null), { buckets: [], invalidCount: 0 });
});
