import test from 'node:test';
import assert from 'node:assert/strict';
import { persistMonitorRefreshSeconds } from '../src/utils/preferences.ts';

test('persists only allowed integer monitor refresh intervals', () => {
  const values = new Map();
  const storage = { setItem: (key, value) => values.set(key, value) };

  assert.equal(persistMonitorRefreshSeconds(5, storage), true);
  assert.equal(values.get('panel_refresh_seconds'), '5');
  assert.equal(persistMonitorRefreshSeconds(30, storage), true);
  assert.equal(values.get('panel_refresh_seconds'), '30');
  assert.equal(persistMonitorRefreshSeconds(60, storage), false);
  assert.equal(persistMonitorRefreshSeconds('10', storage), false);
  assert.equal(values.get('panel_refresh_seconds'), '30');
});
