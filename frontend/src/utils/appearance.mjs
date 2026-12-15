export const themePreferenceEvent = 'control-center-theme-change';

export function normalizeThemePreference(value) {
  return value === 'light' || value === 'dark' ? value : 'system';
}

export function applyThemePreference(value, documentRef = globalThis.document, storage) {
  const theme = normalizeThemePreference(value);
  const systemPrefersDark = globalThis.window?.matchMedia?.('(prefers-color-scheme: dark)').matches === true;
  const effectiveTheme = theme === 'system' ? (systemPrefersDark ? 'dark' : 'light') : theme;
  documentRef.documentElement.dataset.theme = effectiveTheme;
  documentRef.documentElement.dataset.themePreference = theme;
  storage?.setItem('panel_theme', theme);
  return theme;
}

export function cachedThemePreference(storage) {
  return normalizeThemePreference(storage?.getItem('panel_theme'));
}
