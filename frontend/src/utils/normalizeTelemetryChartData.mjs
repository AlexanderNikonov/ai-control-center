/**
 * Removes malformed timestamps from chart inputs and canonicalizes valid ones.
 * Invalid samples are counted so the UI can report dropped source data.
 */
export function normalizeTelemetryChartData(series, events = []) {
  let invalidPointCount = 0;
  const normalizedSeries = (Array.isArray(series) ? series : []).map((line) => ({
    ...line,
    values: (Array.isArray(line?.values) ? line.values : []).flatMap((point) => {
      if (!Array.isArray(point) || point.length < 2 || typeof point[0] !== 'string') {
        invalidPointCount += 1;
        return [];
      }
      const timestamp = parseUtcTimestamp(point[0]);
      if (!Number.isFinite(timestamp)) {
        invalidPointCount += 1;
        return [];
      }
      const value = point[1];
      if (value !== null && (typeof value !== 'number' || !Number.isFinite(value))) {
        invalidPointCount += 1;
        return [];
      }
      return [[new Date(timestamp).toISOString(), value]];
    }),
  }));

  let invalidEventCount = 0;
  const normalizedEvents = (Array.isArray(events) ? events : []).flatMap((event) => {
    if (typeof event?.at !== 'string') {
      invalidEventCount += 1;
      return [];
    }
    const timestamp = parseUtcTimestamp(event.at);
    if (!Number.isFinite(timestamp)) {
      invalidEventCount += 1;
      return [];
    }
    return [{ ...event, at: new Date(timestamp).toISOString() }];
  });

  return { series: normalizedSeries, events: normalizedEvents, invalidPointCount, invalidEventCount };
}

function parseUtcTimestamp(value) {
  const normalized = value.trim().replace(' ', 'T');
  const dateParts = /^(\d{4})-(\d{2})-(\d{2})T/.exec(normalized);
  if (!dateParts) return Number.NaN;
  const [, yearText, monthText, dayText] = dateParts;
  const year = Number(yearText);
  const month = Number(monthText);
  const day = Number(dayText);
  const calendar = new Date(Date.UTC(year, month - 1, day));
  if (calendar.getUTCFullYear() !== year || calendar.getUTCMonth() !== month - 1 || calendar.getUTCDate() !== day) return Number.NaN;
  const timestamp = /^\d{4}-\d\d-\d\dT\d\d:\d\d(?::\d\d(?:\.\d+)?)?$/.test(normalized)
    ? Date.parse(`${normalized}Z`)
    : Date.parse(normalized);
  return Number.isFinite(timestamp) ? timestamp : Number.NaN;
}
