export interface TelemetryPeriodRange {
  from: Date;
  to: Date;
  period: string;
}

export interface SharedTelemetryPeriod {
  period: string;
  from: string;
  to: string;
  source?: string;
}

import { publishTelemetryPeriod, sharedTelemetryPeriodEvent } from './telemetryPeriodSync.mjs';
import { cachedTimezonePreference, fromTimezoneDateTimeInput, timezoneDateParts, toTimezoneDateTimeInput } from './timezone.mjs';
export { sharedTelemetryPeriodEvent };

export function publishSharedTelemetryPeriod(range: TelemetryPeriodRange, source?: string): void {
  publishTelemetryPeriod(range, localStorage, window, source);
}

export const telemetryPeriodOptions = [
  ['live', 'Live — последние 5 минут'], ['5m', 'Последние 5 минут'], ['15m', 'Последние 15 минут'],
  ['30m', 'Последние 30 минут'], ['1h', 'Последний час'], ['3h', 'Последние 3 часа'],
  ['6h', 'Последние 6 часов'], ['12h', 'Последние 12 часов'], ['24h', 'Последние 24 часа'],
  ['today', 'Сегодня'], ['yesterday', 'Вчера'], ['7d', 'Последние 7 дней'], ['30d', 'Последние 30 дней'],
  ['90d', 'Последние 90 дней'], ['month', 'Текущий месяц'], ['previous-month', 'Предыдущий месяц'],
  ['1y', 'Последний год'], ['all', 'Всё доступное время'], ['custom', 'Произвольный период'],
] as const;

export function toLocalDateTimeValue(date: Date): string {
  return toTimezoneDateTimeInput(date);
}

export function resolveTelemetryPeriod(period: string, customFrom = '', customTo = '', now = new Date()): TelemetryPeriodRange {
  const timezone = cachedTimezonePreference();
  const to = period === 'custom' && customTo ? fromTimezoneDateTimeInput(customTo, timezone) ?? new Date(Number.NaN) : new Date(now);
  if (period === 'custom') {
    const from = customFrom ? fromTimezoneDateTimeInput(customFrom, timezone) ?? new Date(Number.NaN) : new Date(to.getTime() - 60 * 60_000);
    return { from, to, period };
  }

  const minutes: Record<string, number> = { live: 5, '5m': 5, '15m': 15, '30m': 30, '1h': 60, '3h': 180, '6h': 360, '12h': 720, '24h': 1440 };
  if (minutes[period]) return { from: new Date(to.getTime() - minutes[period] * 60_000), to, period };
  if (period === 'today') {
    const parts = timezoneDateParts(to, timezone);
    if (!parts) return { from: new Date(Number.NaN), to, period };
    return { from: zonedMidnight(parts.year, parts.month, parts.day, timezone), to, period };
  }
  if (period === 'yesterday') {
    const parts = timezoneDateParts(to, timezone);
    if (!parts) return { from: new Date(Number.NaN), to, period };
    const previous = new Date(Date.UTC(parts.year, parts.month - 1, parts.day - 1));
    return { from: zonedMidnight(previous.getUTCFullYear(), previous.getUTCMonth() + 1, previous.getUTCDate(), timezone), to: zonedMidnight(parts.year, parts.month, parts.day, timezone), period };
  }
  if (period === 'month' || period === 'previous-month') {
    const parts = timezoneDateParts(to, timezone);
    if (!parts) return { from: new Date(Number.NaN), to, period };
    const from = period === 'month' ? zonedMidnight(parts.year, parts.month, 1, timezone) : zonedMonthStart(parts.year, parts.month - 1, timezone);
    const end = period === 'month' ? to : zonedMidnight(parts.year, parts.month, 1, timezone);
    return { from, to: end, period };
  }
  if (period === 'all') return { from: new Date('2000-01-01T00:00:00Z'), to, period };
  const days: Record<string, number> = { '7d': 7, '30d': 30, '90d': 90, '1y': 365 };
  return { from: new Date(to.getTime() - (days[period] ?? 30) * 86_400_000), to, period };
}

function zonedMidnight(year: number, month: number, day: number, timezone: string): Date {
  const value = `${String(year).padStart(4, '0')}-${String(month).padStart(2, '0')}-${String(day).padStart(2, '0')}T00:00`;
  return fromTimezoneDateTimeInput(value, timezone) ?? new Date(Number.NaN);
}

function zonedMonthStart(year: number, monthIndex: number, timezone: string): Date {
  const normalized = new Date(Date.UTC(year, monthIndex, 1));
  return zonedMidnight(normalized.getUTCFullYear(), normalized.getUTCMonth() + 1, 1, timezone);
}
