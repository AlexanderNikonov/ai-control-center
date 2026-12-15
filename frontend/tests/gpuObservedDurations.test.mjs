import test from 'node:test';
import assert from 'node:assert/strict';
import { summarizeGpuObservedDurations } from '../src/utils/gpuObservedDurations.mjs';

const sample = (seconds, utilization, temperature) => ({
  sampled_at: new Date(Date.parse('2026-12-13T10:00:00Z') + seconds * 1000).toISOString(),
  gpu_utilization_percent: utilization,
  temperature_c: temperature,
});

test('weights adjacent raw samples and uses configured thermal thresholds', () => {
  const result = summarizeGpuObservedDurations([
    sample(0, 0, 70), sample(5, 25, 76), sample(10, 0.5, 81), sample(15, 4, 79),
  ], 5, { warning: 75, critical: 80 });
  assert.equal(result.utilizationObservedSeconds, 15);
  assert.equal(result.activeSeconds, 5);
  assert.equal(result.idleSeconds, 10);
  assert.equal(result.temperatureObservedSeconds, 15);
  assert.equal(result.warningSeconds, 10);
  assert.equal(result.criticalSeconds, 5);
});

test('excludes long sampling gaps instead of counting them as uptime or downtime', () => {
  const result = summarizeGpuObservedDurations([
    sample(0, 50, 76), sample(5, 50, 76), sample(60, 0, 30), sample(65, 0, 30),
  ], 5, { warning: 75, critical: 80 });
  assert.equal(result.activeSeconds, 5);
  assert.equal(result.idleSeconds, 5);
  assert.equal(result.warningSeconds, 5);
  assert.equal(result.utilizationObservedSeconds, 10);
  assert.equal(result.excludedGapIntervals, 1);
});

test('keeps unavailable metrics null and sorts out-of-order samples', () => {
  const result = summarizeGpuObservedDurations([
    sample(5, 10, 'N/A'), sample(0, null, 73), sample(10, 0, 78),
  ], 5, { warning: 75, critical: null });
  assert.equal(result.utilizationObservedSeconds, 5);
  assert.equal(result.activeSeconds, 5);
  assert.equal(result.temperatureObservedSeconds, 5);
  assert.equal(result.warningSeconds, 0);
  assert.equal(result.criticalSeconds, null);
});

test('does not infer duration from a single sample or unsupported cadence', () => {
  assert.equal(summarizeGpuObservedDurations([sample(0, 10, 77)], 5, { warning: 75 }).activeSeconds, 0);
  assert.equal(summarizeGpuObservedDurations([sample(0, 10, 77), sample(5, 10, 77)], 0).measuredIntervals, 0);
});
