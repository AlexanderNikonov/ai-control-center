import test from 'node:test';
import assert from 'node:assert/strict';
import { serializeJournalEventsCsv } from '../src/utils/journalExport.mjs';

test('journal CSV contains only normalized event fields and quotes separators', () => {
  const csv = serializeJournalEventsCsv([{
    occurred_at: '2026-12-13T00:00:00Z', source_unit: 'kernel', priority: 3,
    severity: 'error', event_code: 'nvidia.xid.79@0000:03:00', message_id: null,
    errno: null, message: 'NVIDIA Xid 79; источник текст не сохранялся',
  }]);
  assert.match(csv, /"Время UTC";"Источник"/);
  assert.match(csv, /"NVIDIA Xid 79; источник текст не сохранялся"/);
  assert.doesNotMatch(csv, /prompt|response|Authorization/i);
});

test('journal CSV neutralizes spreadsheet formulas and preserves missing values', () => {
  const csv = serializeJournalEventsCsv([{
    occurred_at: '2026-12-13T00:00:00Z', source_unit: '=1+1', priority: 3,
    severity: 'warning', event_code: '+HYPERLINK("https://invalid")', message_id: null,
    errno: null, message: 'safe',
  }]);
  assert.match(csv, /"'=1\+1"/);
  assert.match(csv, /"'\+HYPERLINK\(""https:\/\/invalid""\)"/);
  assert.match(csv, /;"";"";"safe"$/);
});
