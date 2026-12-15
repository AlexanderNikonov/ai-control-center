import test from 'node:test';
import assert from 'node:assert/strict';
import {
  chartSeriesStorageKey,
  chartExportSeries,
  readHiddenChartSeries,
  selectedChartSeries,
  visibleChartSeries,
  writeHiddenChartSeries,
} from '../src/utils/chartSeriesVisibility.mjs';
import { serializeTelemetryCsv, serializeTelemetryJson } from '../src/utils/telemetryExports.mjs';

function memoryStorage(initial = {}) {
  const values = new Map(Object.entries(initial));
  return {
    getItem: key => values.get(key) ?? null,
    setItem: (key, value) => values.set(key, value),
  };
}

test('hidden chart series persist and only currently available names are restored', () => {
  const storage = memoryStorage();
  const names = ['GPU 0', 'GPU 1', 'GPU 2'];
  assert.deepEqual(writeHiddenChartSeries(storage, 'gpu-load', ['GPU 1', 'Removed', 'GPU 1'], names), ['GPU 1']);
  assert.deepEqual(readHiddenChartSeries(storage, 'gpu-load', ['GPU 0', 'GPU 1']), ['GPU 1']);
  assert.deepEqual(selectedChartSeries(['GPU 1'], ['GPU 0', 'GPU 1']), { 'GPU 0': true, 'GPU 1': false });
});

test('corrupt or unavailable browser storage fails open without hiding data', () => {
  const storage = { getItem: () => '{', setItem: () => { throw new Error('quota'); } };
  assert.deepEqual(readHiddenChartSeries(storage, 'cpu', ['CPU']), []);
  assert.deepEqual(writeHiddenChartSeries(storage, 'cpu', ['CPU'], ['CPU']), ['CPU']);
});

test('exports can use the same visible series selection as the chart', () => {
  const series = [
    { name: 'GPU 0', color: '#000000', values: [['2026-12-13T10:00:00Z', 1]] },
    { name: 'GPU 1', color: '#ffffff', values: [['2026-12-13T10:00:05Z', null]] },
  ];
  assert.deepEqual(visibleChartSeries(series, ['GPU 1']), [series[0]]);
  assert.deepEqual(chartExportSeries(series, ['GPU 1']), [series[0]]);
  const allRangeSeries = chartExportSeries(series, ['GPU 1'], 'all');
  assert.deepEqual(allRangeSeries, series);
  assert.notEqual(chartExportSeries(series, [], 'all'), series);
  assert.match(serializeTelemetryCsv('Загрузка GPU', '%', allRangeSeries), /GPU 0/);
  assert.match(serializeTelemetryCsv('Загрузка GPU', '%', allRangeSeries), /GPU 1/);
  assert.deepEqual(JSON.parse(serializeTelemetryJson('Загрузка GPU', '%', allRangeSeries)).series[1].values, [
    { timestamp: '2026-12-13T10:00:05Z', value: null },
  ]);
});

test('storage keys are namespaced and bounded', () => {
  assert.equal(chartSeriesStorageKey('gpu'), 'ai-control-center:chart-series:gpu');
  assert.ok(chartSeriesStorageKey('x'.repeat(500)).length < 200);
});
