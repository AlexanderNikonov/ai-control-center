import test from 'node:test';
import assert from 'node:assert/strict';
import { modelRatePoints, modelStateSegments, stableModelColor, summarizeRates } from '../src/utils/modelComparison.mjs';

test('raw model rates are based on adjacent cumulative counter deltas', () => {
  const result = modelRatePoints([
    { sampled_at: '2026-12-13T00:00:00Z', prompt_tokens_total: 100, prompt_seconds_total: 2 },
    { sampled_at: '2026-12-13T00:00:03Z', prompt_tokens_total: 160, prompt_seconds_total: 5 },
  ], 'prompt_tokens_total', 'prompt_seconds_total');
  assert.deepEqual(result.map((point) => point.value), [null, 20]);
});

test('counter reset and unavailable values produce gaps instead of fabricated throughput', () => {
  const result = modelRatePoints([
    { sampled_at: '2026-12-13T00:00:00Z', decode_tokens_total: 500, decode_seconds_total: 5 },
    { sampled_at: '2026-12-13T00:00:01Z', decode_tokens_total: 3, decode_seconds_total: 1 },
    { sampled_at: '2026-12-13T00:00:02Z', decode_tokens_total: null, decode_seconds_total: 2 },
    { sampled_at: '2026-12-13T00:00:03Z', decode_tokens_total: 20, decode_seconds_total: 4 },
  ], 'decode_tokens_total', 'decode_seconds_total');
  assert.deepEqual(result.map((point) => point.value), [null, null, null, null]);
});

test('rollup rates reject buckets containing counter resets', () => {
  const result = modelRatePoints([
    { sampled_at: '2026-12-13T00:00:00Z', prompt_tokens_total_delta: 100, prompt_seconds_total_delta: 4, prompt_tokens_total_counter_resets: 0, prompt_seconds_total_counter_resets: 0 },
    { sampled_at: '2026-12-13T00:00:15Z', prompt_tokens_total_delta: 200, prompt_seconds_total_delta: 5, prompt_tokens_total_counter_resets: 1, prompt_seconds_total_counter_resets: 0 },
  ], 'prompt_tokens_total', 'prompt_seconds_total', 'rollup');
  assert.deepEqual(result.map((point) => point.value), [25, null]);
});

test('invalid timestamps are skipped and break cumulative-counter baselines', () => {
  const result = modelRatePoints([
    { sampled_at: '2026-12-13T00:00:00Z', prompt_tokens_total: 100, prompt_seconds_total: 2 },
    { sampled_at: 'not-a-date', prompt_tokens_total: 140, prompt_seconds_total: 4 },
    { sampled_at: '2026-12-13T00:00:05Z', prompt_tokens_total: 200, prompt_seconds_total: 7 },
  ], 'prompt_tokens_total', 'prompt_seconds_total');
  assert.deepEqual(result.map((point) => point.value), [null, null]);
  assert.equal(result[1].sampled_at, '2026-12-13T00:00:05.000Z');
});

test('state timeline ignores invalid dates and normalizes SQL UTC timestamps', () => {
  const from = Date.parse('2026-12-13T00:00:00Z');
  const segments = modelStateSegments([
    { sampled_at: 'bad-date', status: 'loaded' },
    { sampled_at: '2026-12-13 00:00:15', status: 'unloaded' },
  ], from, from + 60_000, 'raw', 15);
  assert.equal(segments.length, 1);
  assert.equal(segments[0].sampled_at, '2026-12-13T00:00:15.000Z');
});

test('model colors are stable across page reloads and summaries ignore gaps', () => {
  assert.equal(stableModelColor('qwen4-original'), stableModelColor('qwen4-original'));
  assert.notEqual(stableModelColor('qwen4-original'), stableModelColor('gpt-oss-20b'));
  assert.deepEqual(summarizeRates([{ sampled_at: '2026-12-13T00:00:00Z', value: 10 }, { sampled_at: '2026-12-13T00:00:15Z', value: null }, { sampled_at: '2026-12-13T00:00:30Z', value: 30 }]), {
    count: 2, average: 20, maximum: 30,
  });
  assert.deepEqual(summarizeRates([{ sampled_at: '2026-12-13T00:00:00Z', value: null }]), { count: 0, average: null, maximum: null });
});

test('raw state samples occupy only one observed cadence and leave outages blank', () => {
  const from = Date.parse('2026-12-13T00:00:00Z');
  const samples = modelStateSegments([
    { sampled_at: '2026-12-13T00:00:00Z', status: 'loaded' },
    { sampled_at: '2026-12-13T00:00:15Z', status: 'unloaded' },
    { sampled_at: '2026-12-13T00:05:00Z', status: 'loaded' },
  ], from, from + 600_000, 'raw', 15);
  assert.equal(samples.length, 3);
  assert.equal(samples[0].width_percent, 2.5);
  assert.equal(samples[1].left_percent, 2.5);
  assert.equal(samples[2].left_percent, 50);
});

test('rollup state bins preserve measured observation shares and bucket gaps', () => {
  const from = Date.parse('2026-12-13T00:00:00Z');
  const bins = modelStateSegments([
    { sampled_at: '2026-12-13T00:00:00Z', bucket_seconds: 60, status_observations: { loaded: 3, unloaded: 1 } },
    { sampled_at: '2026-12-13T00:02:00Z', bucket_seconds: 60, status_observations: { loading: 2 } },
  ], from, from + 180_000, 'rollup');
  assert.equal(bins.length, 2);
  assert.deepEqual(bins[0].states.map(({ status, share_percent }) => [status, share_percent]), [['loaded', 75], ['unloaded', 25]]);
  assert.ok(Math.abs(bins[0].width_percent - (100 / 3)) < 1e-10);
  assert.ok(Math.abs(bins[1].left_percent - (200 / 3)) < 1e-10);
  assert.equal(bins[1].observations, 2);
});
