import assert from 'node:assert/strict';
import test from 'node:test';
import * as echarts from 'echarts';
import { telemetryLineSeries } from '../src/utils/telemetryLineSeries.mjs';
import { telemetryYAxisBounds } from '../src/utils/telemetryYAxis.mjs';

const color = '#596be3';
const values = [
  ['2026-12-14T10:00:00.000Z', 2],
  ['2026-12-14T10:01:00.000Z', 4],
  ['2026-12-14T10:02:00.000Z', 3],
];

test('telemetry series explicitly carries a visible stroke and keeps measured values', () => {
  const series = telemetryLineSeries({ name: 'Энергия GPU', color, values }, 60);

  assert.equal(series.type, 'line');
  assert.equal(series.zlevel, 0);
  assert.equal(series.z, 100);
  assert.equal(series.color, color);
  assert.deepEqual(series.lineStyle, { color, width: 3, opacity: 1, type: 'solid' });
  assert.deepEqual(series.itemStyle, { color });
  assert.deepEqual(series.data, values);
  assert.equal(series.connectNulls, false);
});

test('ECharts SVG renderer paints a colored line path for measured telemetry points', () => {
  const chart = echarts.init(null, null, { renderer: 'svg', ssr: true, width: 640, height: 320 });

  try {
    chart.setOption({
      animation: false,
      xAxis: { type: 'time' },
      yAxis: { type: 'value' },
      series: [telemetryLineSeries({ name: 'Энергия GPU', color, values }, 60)],
    });
    const svg = chart.renderToSVGString();
    // Axes also contain <path> elements, so assert the actual colored series
    // stroke rather than merely the presence of any SVG path.
    assert.match(svg, new RegExp(`<path[^>]+d="M[^\"]+"[^>]+stroke="${color}"[^>]+stroke-width="3"`));
  } finally {
    chart.dispose();
  }
});

test('downsampled energy series still paints a connected stroke after one short sample interval', () => {
  const sparseRollup = [0, 5, 65, 125, 185].map((seconds, index) => [
    new Date(seconds * 1000).toISOString(), index + 1,
  ]);
  const chart = echarts.init(null, null, { renderer: 'svg', ssr: true, width: 640, height: 320 });
  try {
    chart.setOption({
      animation: false,
      xAxis: { type: 'time' },
      yAxis: { type: 'value', min: 0 },
      series: [telemetryLineSeries({ name: 'Энергия и активность LLM-запросов', color, values: sparseRollup }, 5)],
    });
    const svg = chart.renderToSVGString();
    assert.match(svg, new RegExp(`<path[^>]+d="M[^\"]+"[^>]+stroke="${color}"[^>]+stroke-width="3"`));
  } finally {
    chart.dispose();
  }
});

test('energy and request activity lines remain connected across mixed valid bucket cadences', () => {
  const timestamps = [0, 300, 360, 660, 720].map(seconds => new Date(seconds * 1000).toISOString());
  const activitySeries = [
    telemetryLineSeries({
      name: 'Энергия GPU вне LLM-запросов', color,
      values: timestamps.map((at, index) => [at, index === 2 ? 0.02 : 0.01]),
    }, 60),
    telemetryLineSeries({
      name: 'Энергия GPU во время LLM-запросов', color: '#24a278',
      values: timestamps.map(at => [at, 0]),
    }, 60),
  ];
  assert.ok(activitySeries.every(series => series.data.every(point => point[1] !== null)));

  const zeroBounds = telemetryYAxisBounds(activitySeries.map(series => ({
    name: series.name,
    values: series.data,
  })), 0);
  const chart = echarts.init(null, null, { renderer: 'svg', ssr: true, width: 640, height: 320 });
  try {
    chart.setOption({
      animation: false,
      xAxis: { type: 'time', axisLine: { onZero: false } },
      yAxis: { type: 'value', min: zeroBounds.min, max: zeroBounds.max },
      series: activitySeries,
    });
    const svg = chart.renderToSVGString();
    assert.match(svg, new RegExp(`<path[^>]+d="M[^\"]+"[^>]+stroke="${color}"[^>]+stroke-width="3`));
    assert.match(svg, /<path[^>]+d="M[^\"]+"[^>]+stroke="#24a278"[^>]+stroke-width="3/);
  } finally {
    chart.dispose();
  }
});

test('flat zero-valued energy remains a visible series on the zero baseline', () => {
  const chart = echarts.init(null, null, { renderer: 'svg', ssr: true, width: 640, height: 320 });
  try {
    const zeroValues = values.map(([at]) => [at, 0]);
    const bounds = telemetryYAxisBounds([{ name: 'Во время LLM-запроса', color, values: zeroValues }], 0);
    chart.setOption({
      animation: false,
      xAxis: { type: 'time', axisLine: { onZero: false } },
      yAxis: { type: 'value', min: bounds.min, max: bounds.max },
      series: [telemetryLineSeries({
        name: 'Во время LLM-запроса', color, values: zeroValues,
      }, 60)],
    });
    const svg = chart.renderToSVGString();
    assert.match(svg, new RegExp(`<path[^>]+d="M[^\"]+"[^>]+stroke="${color}"[^>]+stroke-width="3"`));
    assert.deepEqual(bounds, { min: -1, max: 1, zeroHeadroom: true });
  } finally {
    chart.dispose();
  }
});

test('SVG rendering preserves explicit telemetry null gaps', () => {
  const sparse = telemetryLineSeries({
    name: 'Энергия GPU',
    color,
    values: [values[0], ['2026-12-14T10:01:00.000Z', null], values[2]],
  }, 60);
  assert.equal(sparse.connectNulls, false);
  assert.deepEqual(sparse.data.map((point) => point[1]), [2, null, 3]);

  const chart = echarts.init(null, null, { renderer: 'svg', ssr: true, width: 640, height: 320 });
  try {
    chart.setOption({
      animation: false,
      xAxis: { type: 'time' },
      yAxis: { type: 'value' },
      series: [sparse],
    });
    assert.match(chart.renderToSVGString(), /<svg/);
  } finally {
    chart.dispose();
  }
});
