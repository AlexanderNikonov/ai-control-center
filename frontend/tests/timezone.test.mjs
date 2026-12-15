import test from 'node:test';
import assert from 'node:assert/strict';
import {
  applyTimezonePreference,
  cachedTimezonePreference,
  formatDateTime,
  formatTime,
  fromTimezoneDateTimeInput,
  normalizeTimezonePreference,
  timezonePreferenceEvent,
  toTimezoneDateTimeInput,
} from '../src/utils/timezone.mjs';

function storageFixture(initial = {}) {
  const values = new Map(Object.entries(initial));
  return {
    values,
    getItem: key => values.get(key) ?? null,
    setItem: (key, value) => values.set(key, value),
  };
}

test('accepts IANA zones and falls back safely for invalid preferences', () => {
  assert.equal(normalizeTimezonePreference('Europe/Moscow'), 'Europe/Moscow');
  assert.equal(normalizeTimezonePreference('system'), 'system');
  assert.equal(normalizeTimezonePreference('../../etc/passwd'), 'system');
  assert.equal(normalizeTimezonePreference(42), 'system');
});

test('stores the preference and broadcasts one change event', () => {
  const storage = storageFixture();
  const target = new EventTarget();
  let observed = 0;
  target.addEventListener(timezonePreferenceEvent, () => { observed += 1; });

  assert.equal(applyTimezonePreference('Europe/Moscow', storage, target), 'Europe/Moscow');
  assert.equal(storage.getItem('ui_timezone'), 'Europe/Moscow');
  assert.equal(cachedTimezonePreference(storage), 'Europe/Moscow');
  assert.equal(observed, 1);
});

test('formats UTC timestamps in the selected timezone', () => {
  const instant = '2026-01-15T12:34:00Z';
  const formatted = formatDateTime(instant, { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' }, undefined, 'Europe/Moscow');
  assert.match(formatted, /15.*2026/);
  assert.match(formatted, /15:34/);
  assert.equal(formatTime(instant, { hour: '2-digit', minute: '2-digit' }, undefined, 'Europe/Moscow'), '15:34');
  assert.equal(formatTime(instant, { hour: '2-digit', minute: '2-digit' }, undefined, 'UTC'), '12:34');
});

test('converts wall-clock values to and from timezone-aware inputs', () => {
  const instant = new Date('2026-07-01T10:20:00Z');
  const input = toTimezoneDateTimeInput(instant, 'Europe/Berlin');
  assert.equal(input, '2026-07-01T12:20');
  assert.equal(fromTimezoneDateTimeInput(input, 'Europe/Berlin')?.toISOString(), '2026-07-01T10:20:00.000Z');
});

test('rejects nonexistent wall-clock times during the spring DST transition', () => {
  assert.equal(fromTimezoneDateTimeInput('2026-03-29T02:30', 'Europe/Berlin'), null);
});

