import test from 'node:test';
import assert from 'node:assert/strict';
import { buildRequestTimeline, requestTimelineRange } from '../src/utils/requestTimeline.mjs';

test('aggregates only measured GPU values and leaves missing fields unavailable', () => {
  const gpu = [
    { sampled_at: '2026-12-13T10:00:00Z', gpu_utilization_percent: '40', temperature_c: '50', memory_used_bytes: '400', memory_total_bytes: '1000', power_usage_watts: '80' },
    { sampled_at: '2026-12-13T10:00:04Z', gpu_utilization_percent: '60', temperature_c: null, memory_used_bytes: '600', memory_total_bytes: '1000', power_usage_watts: null },
    { sampled_at: 'bad-date', gpu_utilization_percent: 99 },
  ];
  const system = [{ sampled_at: '2026-12-13T10:00:00Z', cpu_usage_percent: '25', memory_used_bytes: '750', memory_total_bytes: '1000' }];
  const result = buildRequestTimeline(gpu, system, 5);
  assert.deepEqual(result.gpuUtilization, [['2026-12-13T10:00:00.000Z', 50]]);
  assert.deepEqual(result.gpuMaxTemperature, [['2026-12-13T10:00:00.000Z', 50]]);
  assert.deepEqual(result.gpuVramPercent, [['2026-12-13T10:00:00.000Z', 50]]);
  assert.deepEqual(result.gpuPower, [['2026-12-13T10:00:00.000Z', 80]]);
  assert.deepEqual(result.cpuUtilization, [['2026-12-13T10:00:00.000Z', 25]]);
  assert.deepEqual(result.memoryPercent, [['2026-12-13T10:00:00.000Z', 75]]);
});

test('computes a bounded interval including measured queue and surrounding samples', () => {
  const range = requestTimelineRange({
    started_at: '2026-12-13T10:00:10Z', finished_at: '2026-12-13T10:00:20Z', queue_wait_ms: 5000,
  });
  assert.deepEqual(range, { from: '2026-12-13T09:59:35.000Z', to: '2026-12-13T10:00:50.000Z', truncated: false });
});

test('rejects unfinished requests and caps long request telemetry windows', () => {
  assert.equal(requestTimelineRange({ started_at: '2026-12-13T10:00:00Z', finished_at: null }), null);
  const range = requestTimelineRange({
    started_at: '2026-12-13T10:00:00Z', finished_at: '2026-12-13T12:00:00Z', queue_wait_ms: 0,
  });
  assert.equal(range.truncated, true);
  assert.equal(Date.parse(range.to) - Date.parse(range.from), 3600_000);
});

test('drops impossible calendar dates from request charts and rejects invalid request ranges', () => {
  const timeline = buildRequestTimeline(
    [{ sampled_at: '2026-02-31T10:00:00Z', gpu_utilization_percent: 99 }],
    [{ sampled_at: '2026-13-01 10:00:00', cpu_usage_percent: 99 }],
  );
  assert.deepEqual(timeline.gpuUtilization, []);
  assert.deepEqual(timeline.cpuUtilization, []);
  assert.equal(timeline.counts.gpuBuckets, 0);
  assert.equal(timeline.counts.systemSamples, 0);
  assert.equal(requestTimelineRange({
    started_at: '2026-02-31T10:00:00Z', finished_at: '2026-03-01T10:00:20Z', queue_wait_ms: 0,
  }), null);
});
