export type ThemePreference = 'light' | 'dark' | 'system';

export const themePreferenceEvent: string;
export function normalizeThemePreference(value: unknown): ThemePreference;
export function applyThemePreference(
  value: unknown,
  documentRef?: Pick<Document, 'documentElement'>,
  storage?: Pick<Storage, 'setItem'>,
): ThemePreference;
export function cachedThemePreference(storage?: Pick<Storage, 'getItem'>): ThemePreference;
