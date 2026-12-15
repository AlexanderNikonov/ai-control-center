/** @param {string} value */
function safeText(value) {
  return /^[\u0000-\u0020]*[=+@\-]/.test(value) ? `'${value}` : value;
}

/** @param {string | number | null} value */
function csvCell(value) {
  if (value === null) return '""';
  const text = typeof value === 'string' ? safeText(value) : String(value);
  return `"${text.replaceAll('"', '""')}"`;
}

/**
 * @param {string} title
 * @param {string} unit
 * @param {Array<{name: string, color: string, values: Array<[string, number | null]>}>} series
 * @param {Array<{at: string, label: string, color: string}>} events
 */
export function serializeTelemetryCsv(title, unit, series, events = []) {
  const rows = [['время UTC', 'тип', 'серия или событие', 'значение', 'единица']];
  for (const line of series) {
    for (const [timestamp, value] of line.values) {
      rows.push([timestamp, 'метрика', line.name, value, unit]);
    }
  }
  for (const event of events) rows.push([event.at, 'событие', event.label, null, '']);
  return `\uFEFF${rows.map(row => row.map(csvCell).join(',')).join('\r\n')}\r\n`;
}

/**
 * @param {string} title
 * @param {string} unit
 * @param {Array<{name: string, color: string, values: Array<[string, number | null]>}>} series
 * @param {Array<{at: string, label: string, color: string}>} events
 */
export function serializeTelemetryJson(title, unit, series, events = []) {
  return JSON.stringify({
    title,
    unit,
    series: series.map(line => ({
      name: line.name,
      color: line.color,
      values: line.values.map(([timestamp, value]) => ({ timestamp, value })),
    })),
    events: events.map(event => ({ timestamp: event.at, label: event.label, color: event.color })),
  }, null, 2);
}
