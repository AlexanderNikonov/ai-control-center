export const timezonePreferenceEvent: string;
export const timezonePreferenceKey: string;
export function normalizeTimezonePreference(value: unknown): string;
export function cachedTimezonePreference(storage?: Pick<Storage, 'getItem'>): string;
export function applyTimezonePreference(
  value: unknown,
  storage?: Pick<Storage, 'setItem'>,
  target?: EventTarget,
): string;
export function formatDateTime(
  value: string | Date,
  localeOrOptions?: string | Intl.DateTimeFormatOptions,
  maybeOptions?: Intl.DateTimeFormatOptions,
  preference?: string,
): string;
export function formatTime(
  value: string | Date,
  localeOrOptions?: string | Intl.DateTimeFormatOptions,
  maybeOptions?: Intl.DateTimeFormatOptions,
  preference?: string,
): string;
export function toTimezoneDateTimeInput(value: string | Date, preference?: string): string;
export function fromTimezoneDateTimeInput(value: string, preference?: string): Date | null;
export function timezoneDateParts(value: string | Date, preference?: string): { year: number; month: number; day: number } | null;
