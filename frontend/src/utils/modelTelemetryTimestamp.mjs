/**
 * Convert router/database timestamps into chart-safe UTC ISO strings.
 * Invalid values are deliberately returned as null so callers can preserve a gap.
 */
export function normalizeModelTelemetryTimestamp(value) {
  if (typeof value !== 'string' || value.trim() === '') return null;
  const timestamp = value.trim().replace(' ', 'T');
  const dateParts = /^(\d{4})-(\d{2})-(\d{2})/.exec(timestamp);
  if (!dateParts) return null;
  const year = Number(dateParts[1]);
  const month = Number(dateParts[2]);
  const day = Number(dateParts[3]);
  const calendarDate = new Date(Date.UTC(year, month - 1, day));
  if (calendarDate.getUTCFullYear() !== year || calendarDate.getUTCMonth() !== month - 1 || calendarDate.getUTCDate() !== day) return null;
  const zonedTimestamp = /(?:Z|[+-]\d{2}:\d{2})$/i.test(timestamp) ? timestamp : `${timestamp}Z`;
  const milliseconds = Date.parse(zonedTimestamp);
  if (!Number.isFinite(milliseconds)) return null;
  const date = new Date(milliseconds);
  return Number.isFinite(date.getTime()) ? date.toISOString() : null;
}
