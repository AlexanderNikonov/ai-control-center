let identity = null;
let loaded = false;
let loading = null;
let preferences = {};
const pending = new Map();
const dirty = new Set();

function identityKey(value) {
  if (!value) return null;
  return value;
}

function resetFor(nextIdentity) {
  const next = identityKey(nextIdentity);
  if (identity === next) return;
  for (const entry of pending.values()) clearTimeout(entry.timer);
  pending.clear();
  dirty.clear();
  identity = next;
  loaded = false;
  loading = null;
  preferences = {};
}

export async function loadChartSeriesPreferences(identityValue, fetchAll) {
  resetFor(identityValue);
  if (!identity) return {};
  if (!loaded) {
    const requestIdentity = identity;
    loading ??= Promise.resolve().then(fetchAll).then((result) => {
      if (requestIdentity === identity && result && typeof result === 'object') {
        const remote = Object.fromEntries(Object.entries(result).filter(([key, value]) =>
          typeof key === 'string' && Array.isArray(value) && value.every((name) => typeof name === 'string')));
        for (const [key, value] of Object.entries(remote)) {
          if (!dirty.has(key)) preferences[key] = value;
        }
        loaded = true;
      }
      return preferences;
    }).catch(() => {
      if (requestIdentity === identity) loaded = true;
      return preferences;
    }).finally(() => { if (requestIdentity === identity) loading = null; });
  }
  return loading ?? preferences;
}

export function saveChartSeriesPreference(identityValue, key, hidden, save, delay = 350) {
  resetFor(identityValue);
  if (!identity || typeof key !== 'string' || !Array.isArray(hidden)) return;
  preferences[key] = [...hidden];
  dirty.add(key);
  const previous = pending.get(key);
  if (previous) clearTimeout(previous.timer);
  const entry = { hidden: [...hidden], timer: null };
  entry.timer = setTimeout(async () => {
    pending.delete(key);
    try { await save(key, entry.hidden); } catch { /* Local storage remains the offline fallback. */ }
  }, delay);
  pending.set(key, entry);
}

export function cachedChartSeriesPreference(identityValue, key) {
  resetFor(identityValue);
  return Array.isArray(preferences[key]) ? [...preferences[key]] : null;
}

export function clearChartSeriesPreferences() {
  resetFor(null);
}
