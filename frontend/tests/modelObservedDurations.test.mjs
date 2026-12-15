import test from 'node:test';
import assert from 'node:assert/strict';
import { modelObservedDurations } from '../src/utils/modelObservedDurations.mjs';

const base = Date.parse('2026-12-15T00:00:00Z');

test('raw model durations count measured source intervals and split loaded serving from idle', () => {
  const summary = modelObservedDurations([
    { sampled_at: new Date(base).toISOString(), status: 'loaded', requests_processing: 1 },
    { sampled_at: new Date(base + 15_000).toISOString(), status: 'loaded', requests_processing: 0 },
    { sampled_at: new Date(base + 30_000).toISOString(), status: 'loading', requests_processing: null },
  ], base, base + 45_000, 'raw', 15);

  assert.equal(summary.coveredSeconds, 45);
  assert.equal(summary.loadedSeconds, 30);
  assert.equal(summary.servingSeconds, 15);
  assert.equal(summary.idleSeconds, 15);
  assert.equal(summary.workloadCoverageSeconds, 30);
  assert.equal(summary.stateSeconds.loading, 15);
  assert.equal(summary.coveragePercent, 100);
});

test('raw samples do not bridge missing intervals and clip to the selected period', () => {
  const summary = modelObservedDurations([
    { sampled_at: new Date(base - 5_000).toISOString(), status: 'loaded', requests_processing: 1 },
    { sampled_at: new Date(base + 60_000).toISOString(), status: 'unloaded', requests_processing: null },
  ], base, base + 75_000, 'raw', 15);

  assert.equal(summary.coveredSeconds, 25);
  assert.equal(summary.loadedSeconds, 10);
  assert.equal(summary.stateSeconds.unloaded, 15);
  assert.ok(Math.abs(summary.coveragePercent - 100 / 3) < 1e-9);
});

test('rollup categorical observation shares are measured while serving versus idle stays unavailable', () => {
  const summary = modelObservedDurations([
    { sampled_at: new Date(base).toISOString(), bucket_seconds: 60, status_observations: { loaded: 3, loading: 1 } },
  ], base, base + 120_000, 'rollup');

  assert.equal(summary.coveredSeconds, 60);
  assert.equal(summary.loadedSeconds, 45);
  assert.equal(summary.stateSeconds.loading, 15);
  assert.equal(summary.servingSeconds, 0);
  assert.equal(summary.idleSeconds, 0);
  assert.equal(summary.workloadAvailable, false);
  assert.equal(summary.coveragePercent, 50);
});

test('partial rollup buckets are excluded because their state distribution cannot be split safely', () => {
  const summary = modelObservedDurations([
    { sampled_at: new Date(base).toISOString(), bucket_seconds: 60, status_observations: { loaded: 10 } },
  ], base + 1_000, base + 60_000, 'rollup');

  assert.equal(summary.coveredSeconds, 0);
  assert.equal(summary.loadedSeconds, 0);
});

test('malformed dates and empty windows produce no fabricated duration', () => {
  const summary = modelObservedDurations([
    { sampled_at: 'not-a-date', status: 'loaded', requests_processing: 1 },
  ], base, base, 'raw', 15);

  assert.equal(summary.coveredSeconds, 0);
  assert.equal(summary.loadedSeconds, 0);
  assert.equal(summary.coveragePercent, 0);
});
