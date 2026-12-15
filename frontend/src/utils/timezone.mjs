export const timezonePreferenceEvent = 'ai-control-center-timezone-preference-change';
export const timezonePreferenceKey = 'ui_timezone';

export function normalizeTimezonePreference(value) {
  if (value === 'system') return 'system';
  if (typeof value !== 'string' || value.length > 64) return 'system';
  try {
    new Intl.DateTimeFormat('en-US', { timeZone: value });
    return value;
  } catch {
    return 'system';
  }
}

export function cachedTimezonePreference(storage = globalThis.localStorage) {
  try {
    return normalizeTimezonePreference(storage?.getItem(timezonePreferenceKey));
  } catch {
    return 'system';
  }
}

export function applyTimezonePreference(value, storage = globalThis.localStorage, target = globalThis.window) {
  const preference = normalizeTimezonePreference(value);
  try {
    storage?.setItem(timezonePreferenceKey, preference);
  } catch {
    // Keep rendering in the system timezone when browser storage is unavailable.
  }
  target?.dispatchEvent?.(new CustomEvent(timezonePreferenceEvent, { detail: preference }));
  return preference;
}

function parseInstant(value) {
  if (value instanceof Date) return value;
  if (typeof value !== 'string') return new Date(Number.NaN);
  const normalized = /^\d{4}-\d\d-\d\d[ T]\d\d:\d\d(?::\d\d(?:\.\d+)?)?$/.test(value)
    ? `${value.replace(' ', 'T')}${/[zZ]|[+-]\d\d:\d\d$/.test(value) ? '' : 'Z'}`
    : value;
  return new Date(normalized);
}

function formatOptions(options, preference) {
  const timezone = normalizeTimezonePreference(preference);
  return timezone === 'system' ? options : { ...options, timeZone: timezone };
}

function normalizedFormatArguments(localeOrOptions, maybeOptions, defaultOptions) {
  if (typeof localeOrOptions === 'string') return maybeOptions ?? defaultOptions;
  return localeOrOptions ?? defaultOptions;
}

export function formatDateTime(value, localeOrOptions = { dateStyle: 'medium', timeStyle: 'short' }, maybeOptions, preference = cachedTimezonePreference()) {
  const date = parseInstant(value);
  if (!Number.isFinite(date.getTime())) return 'Недоступно';
  const options = normalizedFormatArguments(localeOrOptions, maybeOptions, { dateStyle: 'medium', timeStyle: 'short' });
  return new Intl.DateTimeFormat('ru-RU', formatOptions(options, preference)).format(date);
}

export function formatTime(value, localeOrOptions = { hour: '2-digit', minute: '2-digit' }, maybeOptions, preference = cachedTimezonePreference()) {
  const options = normalizedFormatArguments(localeOrOptions, maybeOptions, { hour: '2-digit', minute: '2-digit' });
  return formatDateTime(value, options, undefined, preference);
}

function getParts(date, timezone) {
  const formatter = new Intl.DateTimeFormat('en-GB', {
    timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23',
  });
  return Object.fromEntries(formatter.formatToParts(date).filter(part => part.type !== 'literal').map(part => [part.type, Number(part.value)]));
}

function zoneOffsetMilliseconds(instant, timezone) {
  const parts = getParts(new Date(instant), timezone);
  const representedAsUtc = Date.UTC(parts.year, parts.month - 1, parts.day, parts.hour, parts.minute, parts.second);
  return representedAsUtc - Math.floor(instant / 1000) * 1000;
}

export function toTimezoneDateTimeInput(value, preference = cachedTimezonePreference()) {
  const date = parseInstant(value);
  if (!Number.isFinite(date.getTime())) return '';
  const timezone = normalizeTimezonePreference(preference);
  const parts = timezone === 'system'
    ? { year: date.getFullYear(), month: date.getMonth() + 1, day: date.getDate(), hour: date.getHours(), minute: date.getMinutes() }
    : getParts(date, timezone);
  return `${String(parts.year).padStart(4, '0')}-${String(parts.month).padStart(2, '0')}-${String(parts.day).padStart(2, '0')}T${String(parts.hour).padStart(2, '0')}:${String(parts.minute).padStart(2, '0')}`;
}

export function fromTimezoneDateTimeInput(value, preference = cachedTimezonePreference()) {
  if (typeof value !== 'string') return null;
  const match = /^(\d{4})-(\d\d)-(\d\d)T(\d\d):(\d\d)(?::(\d\d))?$/.exec(value);
  if (!match) return null;
  const [, year, month, day, hour, minute, second = '0'] = match;
  const wallClockAsUtc = Date.UTC(Number(year), Number(month) - 1, Number(day), Number(hour), Number(minute), Number(second));
  const timezone = normalizeTimezonePreference(preference);
  if (timezone === 'system') {
    const parsed = new Date(value);
    return Number.isFinite(parsed.getTime()) ? parsed : null;
  }
  let instant = wallClockAsUtc;
  for (let attempt = 0; attempt < 4; attempt += 1) instant = wallClockAsUtc - zoneOffsetMilliseconds(instant, timezone);
  const parts = getParts(new Date(instant), timezone);
  if (parts.year !== Number(year) || parts.month !== Number(month) || parts.day !== Number(day)
      || parts.hour !== Number(hour) || parts.minute !== Number(minute)) return null;
  return new Date(instant);
}

export function timezoneDateParts(value, preference = cachedTimezonePreference()) {
  const date = parseInstant(value);
  if (!Number.isFinite(date.getTime())) return null;
  const timezone = normalizeTimezonePreference(preference);
  if (timezone === 'system') return { year: date.getFullYear(), month: date.getMonth() + 1, day: date.getDate() };
  const { year, month, day } = getParts(date, timezone);
  return { year, month, day };
}
