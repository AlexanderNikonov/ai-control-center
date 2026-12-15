import assert from 'node:assert/strict';
import test from 'node:test';
import { serializeTelemetryCsv, serializeTelemetryJson } from '../src/utils/telemetryExports.mjs';

const series = [
  { name: 'GPU "верхний"', color: '#123456', values: [['2026-12-13T10:00:00Z', 42.5], ['2026-12-13T10:00:05Z', null]] },
];

test('CSV export quotes labels, preserves UTC samples and leaves missing measurements blank', () => {
  const csv = serializeTelemetryCsv('Загрузка GPU', '%', series);
  assert.ok(csv.startsWith('\uFEFF"время UTC","тип","серия или событие","значение","единица"'));
  assert.ok(csv.includes('"2026-12-13T10:00:00Z","метрика","GPU ""верхний""","42.5","%"'));
  assert.ok(csv.includes('"2026-12-13T10:00:05Z","метрика","GPU ""верхний""","","%"'));
});

test('CSV export neutralizes formula-like series names', () => {
  const csv = serializeTelemetryCsv('Метрика', 'шт.', [{ name: '=HYPERLINK("https://example.invalid")', color: '#000000', values: [['2026-12-13T10:00:00Z', 1]] }]);
  assert.ok(csv.includes("'=HYPERLINK("));
});

test('JSON export retains series colors and null gap markers without inventing samples', () => {
  const json = JSON.parse(serializeTelemetryJson('Загрузка GPU', '%', series));
  assert.equal(json.title, 'Загрузка GPU');
  assert.equal(json.series[0].color, '#123456');
  assert.deepEqual(json.series[0].values, [
    { timestamp: '2026-12-13T10:00:00Z', value: 42.5 },
    { timestamp: '2026-12-13T10:00:05Z', value: null },
  ]);
  assert.deepEqual(json.events, []);
});

test('CSV and JSON exports include only the selected-range event markers', () => {
  const events = [{ at: '2026-12-13T10:00:03Z', label: 'MariaDB restarted', color: '#b42318' }];
  const csv = serializeTelemetryCsv('CPU', '%', series, events);
  assert.ok(csv.includes('"2026-12-13T10:00:03Z","событие","MariaDB restarted","",""'));
  const json = JSON.parse(serializeTelemetryJson('CPU', '%', series, events));
  assert.deepEqual(json.events, [{ timestamp: '2026-12-13T10:00:03Z', label: 'MariaDB restarted', color: '#b42318' }]);
});

test('event CSV labels are neutralized against spreadsheet formulas', () => {
  const csv = serializeTelemetryCsv('CPU', '%', [], [{ at: '2026-12-13T10:00:00Z', label: '=HYPERLINK("https://example.invalid")', color: '#000000' }]);
  assert.ok(csv.includes("'=HYPERLINK("));
});
