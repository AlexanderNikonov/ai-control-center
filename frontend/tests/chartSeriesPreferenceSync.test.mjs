import test from 'node:test';
import assert from 'node:assert/strict';
import {
  cachedChartSeriesPreference,
  clearChartSeriesPreferences,
  loadChartSeriesPreferences,
  saveChartSeriesPreference,
} from '../src/utils/chartSeriesPreferenceSync.mjs';

test('remote chart preferences are loaded once and cached for the same login identity', async () => {
  clearChartSeriesPreferences();
  let fetches = 0;
  const fetchAll = async () => { fetches += 1; return { '/gpu:load': ['GPU 2'] }; };
  assert.deepEqual(await loadChartSeriesPreferences('token-a', fetchAll), { '/gpu:load': ['GPU 2'] });
  assert.deepEqual(await loadChartSeriesPreferences('token-a', fetchAll), { '/gpu:load': ['GPU 2'] });
  assert.equal(fetches, 1);
});

test('preference cache is isolated when account identity changes', async () => {
  assert.deepEqual(await loadChartSeriesPreferences('token-b', async () => ({ '/gpu:load': ['GPU 1'] })), { '/gpu:load': ['GPU 1'] });
  assert.deepEqual(cachedChartSeriesPreference('token-b', '/gpu:load'), ['GPU 1']);
  assert.equal(cachedChartSeriesPreference('token-c', '/gpu:load'), null);
});

test('a local legend change wins over an older in-flight server response', async () => {
  clearChartSeriesPreferences();
  let resolveFetch;
  const pendingFetch = loadChartSeriesPreferences('token-race', () => new Promise((resolve) => { resolveFetch = resolve; }));
  await Promise.resolve();
  saveChartSeriesPreference('token-race', '/gpu:load', ['GPU 2'], async () => undefined, 60_000);
  resolveFetch({ '/gpu:load': ['GPU 1'] });
  await pendingFetch;
  assert.deepEqual(cachedChartSeriesPreference('token-race', '/gpu:load'), ['GPU 2']);
  clearChartSeriesPreferences();
});

test('updates debounce to latest selection and stop at logout', async () => {
  clearChartSeriesPreferences();
  const writes = [];
  const save = async (key, hidden) => writes.push({ key, hidden });
  saveChartSeriesPreference('token-d', '/gpu:load', ['GPU 1'], save, 10);
  saveChartSeriesPreference('token-d', '/gpu:load', ['GPU 2'], save, 10);
  await new Promise((resolve) => setTimeout(resolve, 25));
  assert.deepEqual(writes, [{ key: '/gpu:load', hidden: ['GPU 2'] }]);
  saveChartSeriesPreference('token-d', '/gpu:load', ['GPU 1'], save, 60_000);
  clearChartSeriesPreferences();
  await new Promise((resolve) => setTimeout(resolve, 15));
  assert.equal(writes.length, 1);
});
