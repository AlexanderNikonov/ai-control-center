import test from 'node:test';
import assert from 'node:assert/strict';
import { applyThemePreference, cachedThemePreference, normalizeThemePreference } from './appearance.mjs';

test('normalizes unknown theme values to the system preference', () => {
  assert.equal(normalizeThemePreference('dark'), 'dark');
  assert.equal(normalizeThemePreference('other'), 'system');
  assert.equal(cachedThemePreference({ getItem: () => null }), 'system');
});

test('applies explicit themes and caches the preference', () => {
  const documentRef = { documentElement: { dataset: {} } };
  const stored = new Map();
  const storage = { setItem: (key, value) => stored.set(key, value), getItem: key => stored.get(key) };

  assert.equal(applyThemePreference('dark', documentRef, storage), 'dark');
  assert.equal(documentRef.documentElement.dataset.theme, 'dark');
  assert.equal(documentRef.documentElement.dataset.themePreference, 'dark');
  assert.equal(cachedThemePreference(storage), 'dark');
});

test('system preference resolves from the operating system without losing the saved choice', () => {
  const previousWindow = globalThis.window;
  globalThis.window = { matchMedia: () => ({ matches: true }) };
  const documentRef = { documentElement: { dataset: {} } };
  const stored = new Map();
  const storage = { setItem: (key, value) => stored.set(key, value), getItem: key => stored.get(key) };

  try {
    assert.equal(applyThemePreference('system', documentRef, storage), 'system');
    assert.equal(documentRef.documentElement.dataset.theme, 'dark');
    assert.equal(documentRef.documentElement.dataset.themePreference, 'system');
    assert.equal(cachedThemePreference(storage), 'system');
  } finally {
    if (previousWindow === undefined) delete globalThis.window;
    else globalThis.window = previousWindow;
  }
});
