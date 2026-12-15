import test from 'node:test';
import assert from 'node:assert/strict';
import { buildGpuProcessModelTimeline } from './gpuProcessModelTimeline.mjs';

test('collapses consecutive process samples into observed model intervals', () => {
  const timeline = buildGpuProcessModelTimeline([
    { sampled_at: '2026-12-13 12:00:10.000000', model_id: 'qwen-a' },
    { sampled_at: '2026-12-13 12:00:00.000000', model_id: 'qwen-a' },
    { sampled_at: '2026-12-13 12:00:20.000000', model_id: 'qwen-b' },
  ]);

  assert.deepEqual(timeline, [
    { model_id: 'qwen-a', first_at: '2026-12-13 12:00:00.000000', last_at: '2026-12-13 12:00:10.000000', samples: 2 },
    { model_id: 'qwen-b', first_at: '2026-12-13 12:00:20.000000', last_at: '2026-12-13 12:00:20.000000', samples: 1 },
  ]);
});

test('keeps unconfirmed spans and never bridges long sample gaps', () => {
  const timeline = buildGpuProcessModelTimeline([
    { sampled_at: '2026-12-13T12:00:00Z', model_id: 'qwen-a' },
    { sampled_at: '2026-12-13T12:00:10Z', model_id: null },
    { sampled_at: '2026-12-13T12:00:20Z', model_id: null },
    { sampled_at: '2026-12-13T12:01:00Z', model_id: null },
  ]);

  assert.deepEqual(timeline.map(({ model_id, samples }) => ({ model_id, samples })), [
    { model_id: 'qwen-a', samples: 1 },
    { model_id: null, samples: 2 },
    { model_id: null, samples: 1 },
  ]);
});

test('ignores malformed timestamps and invalid cadence bounds', () => {
  assert.deepEqual(buildGpuProcessModelTimeline([{ sampled_at: 'invalid', model_id: 'qwen-a' }]), []);
  assert.deepEqual(buildGpuProcessModelTimeline([{ sampled_at: '2026-12-13T12:00:00Z', model_id: 'qwen-a' }], 0), []);
});
