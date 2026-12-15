const columns = [
  ['Время UTC', 'occurred_at'],
  ['Источник', 'source_unit'],
  ['Приоритет', 'priority'],
  ['Уровень', 'severity'],
  ['Код события', 'event_code'],
  ['MESSAGE_ID', 'message_id'],
  ['Errno', 'errno'],
  ['Нормализованное описание', 'message'],
];

function cell(value) {
  let text = String(value ?? '');
  if (/^[\s]*[=+@\-\t\r]/.test(text)) text = `'${text}`;
  return `"${text.replace(/"/g, '""')}"`;
}

export function serializeJournalEventsCsv(events) {
  const header = columns.map(([label]) => cell(label)).join(';');
  const rows = events.map((event) => columns.map(([, key]) => cell(event[key])).join(';'));
  return [header, ...rows].join('\r\n');
}
