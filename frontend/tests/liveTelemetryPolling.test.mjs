import test from 'node:test';
import assert from 'node:assert/strict';
import { shouldPollLiveTelemetry } from '../src/utils/liveTelemetryPolling.mjs';

test('only visible live mode polls changing history', () => {
  assert.equal(shouldPollLiveTelemetry('live', true), true);
  assert.equal(shouldPollLiveTelemetry('live', false), false);
  assert.equal(shouldPollLiveTelemetry('custom', true), false);
  assert.equal(shouldPollLiveTelemetry('12h', true), false);
});
