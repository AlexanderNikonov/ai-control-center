<template>
  <section class="surface telemetry-chart-card" :class="{ 'fullscreen-fallback': fullscreenFallback }" :aria-label="title">
    <header class="telemetry-chart-heading">
      <div>
        <h3>{{ title }}</h3>
        <p>{{ subtitle }}</p>
      </div>
      <div class="telemetry-chart-tools">
        <button
          v-if="pointCount"
          class="telemetry-chart-fullscreen"
          type="button"
          :aria-label="fullscreen ? `Выйти из полноэкранного режима: ${title}` : `Развернуть график на весь экран: ${title}`"
          :aria-pressed="fullscreen"
          @click="toggleFullscreen"
        >
          <Minimize2 v-if="fullscreen" :size="14" />
          <Maximize2 v-else :size="14" />
          {{ fullscreen ? 'Свернуть' : 'На весь экран' }}
        </button>
        <div v-if="pointCount" class="telemetry-chart-export" role="group" :aria-label="`Экспорт графика ${title}`">
          <button type="button" title="Скачать CSV" :aria-label="`Скачать CSV: ${title}`" @click="exportCsv">CSV</button>
          <button type="button" title="Скачать JSON" :aria-label="`Скачать JSON: ${title}`" @click="exportJson">JSON</button>
          <button type="button" title="Скачать PNG" :aria-label="`Скачать PNG: ${title}`" :disabled="!chartReady" @click="exportPng">PNG</button>
          <details class="telemetry-chart-full-export">
            <summary :title="`Все линии и точки выбранного периода графика ${title}; независимо от масштаба и скрытых рядов`">Все линии</summary>
            <div class="telemetry-chart-full-export-menu" role="group" :aria-label="`Все линии за выбранный период: ${title}`">
              <button type="button" :aria-label="`Скачать все линии CSV: ${title}`" @click="exportAllCsv">CSV</button>
              <button type="button" :aria-label="`Скачать все линии JSON: ${title}`" @click="exportAllJson">JSON</button>
            </div>
          </details>
        </div>
        <div class="telemetry-chart-meta">
          <span class="telemetry-chart-unit">{{ unit }}</span>
          <span class="telemetry-chart-count">{{ pointCount }} точек в самом длинном ряду</span>
          <span class="telemetry-chart-sync" title="Указатель времени и масштаб синхронизируются с другими графиками этой страницы">Синхр. время</span>
        </div>
      </div>
    </header>
    <div v-if="invalidPointCount || invalidEventCount" class="telemetry-chart-invalid-data" role="status" aria-live="polite">
      Источник вернул некорректное время или значение. Пропущено точек: {{ invalidPointCount }}; событий: {{ invalidEventCount }}.
    </div>
    <div v-if="availability.latestMeasuredAt" class="telemetry-chart-availability" aria-live="polite">
      <span>Последнее измерение: {{ formatMeasuredAt(availability.latestMeasuredAt) }}</span>
      <span v-if="availability.gapCount > 0">Разрывов между измерениями: {{ availability.gapCount }}</span>
      <span v-else>Пропусков между измерениями не обнаружено</span>
    </div>
    <div v-if="!pointCount" class="telemetry-chart-empty" role="status" aria-live="polite">Исторические измерения пока накапливаются.</div>
    <!-- Keep the chart host mounted across empty/loading history updates. ECharts keeps a reference to its DOM node; replacing a v-if canvas can otherwise leave the instance drawing into a detached node. -->
    <div ref="chartRoot" v-show="pointCount > 0" class="telemetry-chart-canvas" />
  </section>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { connect, init, use } from 'echarts/core';
import type { EChartsOption } from 'echarts';
import { LineChart } from 'echarts/charts';
import { DataZoomInsideComponent, DataZoomSliderComponent, GridComponent, LegendComponent, MarkLineComponent, TooltipComponent } from 'echarts/components';
import { CanvasRenderer } from 'echarts/renderers';
import { Maximize2, Minimize2 } from 'lucide-vue-next';
import { summarizeTelemetryAvailability } from '@/utils/telemetryAvailability.mjs';
import { serializeTelemetryCsv, serializeTelemetryJson } from '@/utils/telemetryExports.mjs';
import { formatDateTime, timezonePreferenceEvent } from '@/utils/timezone.mjs';
import { chartPointTimestamp } from '@/utils/chartPointTimestamp.mjs';
import { telemetryLineSeries } from '@/utils/telemetryLineSeries.mjs';
import { chartExportSeries, chartSeriesStorageKey, readHiddenChartSeries, selectedChartSeries, writeHiddenChartSeries } from '@/utils/chartSeriesVisibility.mjs';
import { cachedChartSeriesPreference, loadChartSeriesPreferences, saveChartSeriesPreference } from '@/utils/chartSeriesPreferenceSync.mjs';
import { normalizeTelemetryChartData } from '@/utils/normalizeTelemetryChartData.mjs';
import { telemetryYAxisBounds } from '@/utils/telemetryYAxis.mjs';
import api from '@/api/api';

use([LineChart, DataZoomInsideComponent, DataZoomSliderComponent, GridComponent, LegendComponent, MarkLineComponent, TooltipComponent, CanvasRenderer]);

const chartGroupId = 'ai-control-center-telemetry-charts';
const route = useRoute();
const unavailableStorage = { getItem: () => null, setItem: () => undefined };

function browserStorage(): Storage | typeof unavailableStorage {
  try { return window.localStorage; } catch { return unavailableStorage; }
}

function chartPreferenceIdentity(): string | null {
  try { return window.localStorage.getItem('auth_token'); } catch { return null; }
}

export interface TelemetryChartSeries {
  name: string;
  color: string;
  values: Array<[string, number | null]>;
}

export interface TelemetryChartEvent {
  at: string;
  label: string;
  color: string;
}

const props = defineProps<{
  title: string;
  subtitle: string;
  series: TelemetryChartSeries[];
  unit: string;
  min?: number;
  max?: number;
  expectedIntervalSeconds?: number;
  events?: TelemetryChartEvent[];
  preferenceKey?: string;
}>();
const emit = defineEmits<{ 'time-selected': [timestamp: string] }>();

const chartRoot = ref<HTMLElement | null>(null);
const fullscreen = ref(false);
const fullscreenFallback = ref(false);
const chartReady = ref(false);
const hiddenSeries = ref<string[]>([]);
const normalizedChartData = computed(() => normalizeTelemetryChartData(props.series, props.events ?? []));
const chartSeries = computed(() => normalizedChartData.value.series);
const chartEvents = computed(() => normalizedChartData.value.events);
const yAxisBounds = computed(() => telemetryYAxisBounds(chartSeries.value, props.min, props.max));
const invalidPointCount = computed(() => normalizedChartData.value.invalidPointCount);
const invalidEventCount = computed(() => normalizedChartData.value.invalidEventCount);
const pointCount = computed(() => Math.max(0, ...chartSeries.value.map(line => line.values.filter(point => point[1] !== null).length)));
const availability = computed(() => summarizeTelemetryAvailability(chartSeries.value, props.expectedIntervalSeconds));
const availableSeriesNames = computed(() => props.series.map(line => line.name));
const storageKey = computed(() => props.preferenceKey?.trim() || `${route.path}:${props.title}:${props.unit}`);
let chart: ReturnType<typeof init> | undefined;
let resizeObserver: ResizeObserver | undefined;
let themeObserver: MutationObserver | undefined;
let resizeFrame = 0;
let clickListenerBound = false;
let legendListenerBound = false;

function onLegendSelectionChanged(...args: unknown[]): void {
  const event = args[0];
  const selectedValue = event && typeof event === 'object' && 'selected' in event
    ? (event as { selected?: unknown }).selected
    : undefined;
  const selected = selectedValue && typeof selectedValue === 'object'
    ? selectedValue as Record<string, boolean>
    : {};
  hiddenSeries.value = writeHiddenChartSeries(
    browserStorage(),
    storageKey.value,
    availableSeriesNames.value.filter(name => selected[name] === false),
    availableSeriesNames.value,
  );
  saveChartSeriesPreference(
    chartPreferenceIdentity(),
    storageKey.value,
    hiddenSeries.value,
    async (key, hidden) => { await api.chartSeriesPreferences.save(key, hidden); },
  );
}

function onSeriesPreferenceStorage(event: StorageEvent): void {
  if (event.key !== chartSeriesStorageKey(storageKey.value)) return;
  hiddenSeries.value = readHiddenChartSeries(browserStorage(), storageKey.value, availableSeriesNames.value);
  render();
}

function selectDataPointTime(params: { value?: unknown; data?: unknown }): void {
  const timestamp = chartPointTimestamp(params);
  if (timestamp) emit('time-selected', timestamp);
}

function themeColor(name: string, fallback: string): string {
  return getComputedStyle(document.documentElement).getPropertyValue(name).trim() || fallback;
}

function formatMeasuredAt(timestamp: string): string {
  return formatDateTime(timestamp, { dateStyle: 'medium', timeStyle: 'medium' });
}

function render() {
  if (!chartRoot.value || pointCount.value === 0) return;
  chart ??= init(chartRoot.value, undefined, { renderer: 'canvas' });
  if (!chart) return;
  if (!clickListenerBound) {
    chart.on('click', selectDataPointTime);
    clickListenerBound = true;
  }
  if (!legendListenerBound) {
    chart.on('legendselectchanged', onLegendSelectionChanged);
    legendListenerBound = true;
  }
  if (chart.group !== chartGroupId) {
    chart.group = chartGroupId;
    connect(chartGroupId);
  }
  chartReady.value = true;
  const ink = themeColor('--ink', '#172033');
  const muted = themeColor('--muted', '#647086');
  const line = themeColor('--line', '#e5e9f1');
  const surface = themeColor('--surface', '#ffffff');
  let firstTimestamp = Number.POSITIVE_INFINITY;
  let lastTimestamp = Number.NEGATIVE_INFINITY;
  for (const item of chartSeries.value) {
    for (const point of item.values) {
      const timestamp = Date.parse(point[0]);
      if (!Number.isFinite(timestamp)) continue;
      firstTimestamp = Math.min(firstTimestamp, timestamp);
      lastTimestamp = Math.max(lastTimestamp, timestamp);
    }
  }
  const rangeMs = lastTimestamp > firstTimestamp ? lastTimestamp - firstTimestamp : 0;
  const timeAxisOptions: Intl.DateTimeFormatOptions = rangeMs < 86_400_000
    ? { hour: '2-digit', minute: '2-digit' }
    : { ...(rangeMs >= 365 * 86_400_000 ? { year: '2-digit' } : {}), month: 'short', day: '2-digit', hour: '2-digit', minute: '2-digit' };
  chart.setOption({
    animation: false,
    color: chartSeries.value.map(line => line.color),
    grid: { left: 48, right: 18, top: 24, bottom: 58, containLabel: true },
    backgroundColor: surface,
    legend: {
      type: 'scroll', bottom: 4, textStyle: { color: muted }, pageTextStyle: { color: muted },
      selected: selectedChartSeries(hiddenSeries.value, availableSeriesNames.value),
    },
    tooltip: {
      trigger: 'axis',
      axisPointer: { type: 'cross', label: { backgroundColor: '#475569', formatter: (point: { value?: string | number; axisDimension?: string }) => {
        if (point.value == null) return '';
        if (point.axisDimension !== 'x') return Number(point.value).toLocaleString('ru-RU', { maximumFractionDigits: 1 });
        return formatDateTime(new Date(Number(point.value)), { month: 'short', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit' });
      } } },
      backgroundColor: surface,
      borderColor: line,
      textStyle: { color: ink },
      valueFormatter: (value: string | number) => value == null ? 'Нет измерения' : `${Number(value).toFixed(1)} ${props.unit}`,
    },
    xAxis: {
      type: 'time',
      axisLabel: { color: muted, hideOverlap: true, formatter: (value: string | number) => formatDateTime(new Date(Number(value)), timeAxisOptions) },
      // Keep the time-axis baseline at the bottom of the plot. ECharts defaults
      // it to y=0, which overlays legitimate zero-valued telemetry (common for
      // request-attributed energy, idle rates, and counters) and makes those
      // series look like isolated dots or no line at all.
      axisLine: { onZero: false, lineStyle: { color: line } },
      splitLine: { lineStyle: { color: line } },
    },
    yAxis: {
      type: 'value',
      min: yAxisBounds.value.min,
      max: yAxisBounds.value.max,
      axisLabel: {
        color: muted,
        formatter: yAxisBounds.value.zeroHeadroom
          ? (value: string | number) => Number(value) < 0 ? '' : String(value)
          : undefined,
      },
      axisLine: { show: false },
      splitLine: { lineStyle: { color: line } },
    },
    dataZoom: [
      { type: 'inside', filterMode: 'none' },
      { type: 'slider', height: 16, bottom: 34, borderColor: line, fillerColor: 'rgba(89, 143, 226, .18)', textStyle: { color: muted } },
    ],
    series: chartSeries.value.map((line, index) => {
      return {
        ...telemetryLineSeries(line, props.expectedIntervalSeconds),
        markLine: index === 0 && chartEvents.value.length ? {
          symbol: ['none', 'none'],
          silent: true,
          label: { show: true, position: 'insideEndTop', fontSize: 9, color: ink, formatter: (point: { name?: string }) => point.name ?? 'Событие' },
          lineStyle: { type: 'dashed', width: 1 },
          data: chartEvents.value.map(event => ({ xAxis: event.at, name: event.label, lineStyle: { color: event.color } })),
        } : undefined,
      };
    }),
  } as EChartsOption, { notMerge: false, replaceMerge: ['series'], lazyUpdate: true });
}

function resizeChart() {
  if (resizeFrame) cancelAnimationFrame(resizeFrame);
  resizeFrame = requestAnimationFrame(() => {
    resizeFrame = 0;
    if (chart && chartRoot.value?.clientWidth) chart.resize({ width: chartRoot.value.clientWidth });
  });
}

function fullscreenElement(): HTMLElement | null {
  return chartRoot.value?.closest('.telemetry-chart-card') ?? null;
}

function onFullscreenChange(): void {
  fullscreen.value = document.fullscreenElement === fullscreenElement();
  resizeChart();
}

function onFullscreenKey(event: KeyboardEvent): void {
  if (event.key === 'Escape' && fullscreenFallback.value) {
    fullscreenFallback.value = false;
    fullscreen.value = false;
    resizeChart();
  }
}

async function toggleFullscreen(): Promise<void> {
  const element = fullscreenElement();
  if (!element) return;
  if (document.fullscreenElement === element) {
    try { await document.exitFullscreen(); } catch { /* The browser may already have exited fullscreen. */ }
    return;
  }
  if (fullscreenFallback.value) {
    fullscreenFallback.value = false;
    fullscreen.value = false;
    resizeChart();
    return;
  }
  if (typeof element.requestFullscreen === 'function') {
    try {
      await element.requestFullscreen();
      return;
    } catch {
      // Some embedded browsers deny Fullscreen API; use the local fixed-position fallback.
    }
  }
  fullscreenFallback.value = true;
  fullscreen.value = true;
  requestAnimationFrame(resizeChart);
}

function filenameStem(): string {
  return props.title.normalize('NFKC').replace(/[^\p{L}\p{N}]+/gu, '-').replace(/^-|-$/g, '').slice(0, 80) || 'telemetry-chart';
}

function saveBlob(blob: Blob, extension: string): void {
  const url = URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.href = url;
  link.download = `${filenameStem()}-${new Date().toISOString().replace(/:/g, '-')}.${extension}`;
  link.click();
  window.setTimeout(() => URL.revokeObjectURL(url), 1000);
}

function downloadText(content: string, extension: string, mime: string): void {
  saveBlob(new Blob([content], { type: `${mime};charset=utf-8` }), extension);
}

function exportCsv(): void {
  downloadText(serializeTelemetryCsv(props.title, props.unit, chartExportSeries(chartSeries.value, hiddenSeries.value), chartEvents.value), 'csv', 'text/csv');
}

function exportJson(): void {
  downloadText(serializeTelemetryJson(props.title, props.unit, chartExportSeries(chartSeries.value, hiddenSeries.value), chartEvents.value), 'json', 'application/json');
}

function exportAllCsv(): void {
  downloadText(serializeTelemetryCsv(props.title, props.unit, chartExportSeries(chartSeries.value, hiddenSeries.value, 'all'), chartEvents.value), 'csv', 'text/csv');
}

function exportAllJson(): void {
  downloadText(serializeTelemetryJson(props.title, props.unit, chartExportSeries(chartSeries.value, hiddenSeries.value, 'all'), chartEvents.value), 'json', 'application/json');
}

function exportPng(): void {
  if (!chart) return;
  const dataUrl = chart.getDataURL({ type: 'png', pixelRatio: 2, backgroundColor: themeColor('--surface', '#ffffff') });
  const payload = dataUrl.split(',', 2)[1];
  if (!payload) return;
  const bytes = Uint8Array.from(atob(payload), character => character.charCodeAt(0));
  saveBlob(new Blob([bytes], { type: 'image/png' }), 'png');
}

onMounted(() => {
  hiddenSeries.value = readHiddenChartSeries(browserStorage(), storageKey.value, availableSeriesNames.value);
  render();
  window.addEventListener('storage', onSeriesPreferenceStorage);
  document.addEventListener('fullscreenchange', onFullscreenChange);
  window.addEventListener('keydown', onFullscreenKey);
  if (chartRoot.value) {
    resizeObserver = new ResizeObserver(resizeChart);
    resizeObserver.observe(chartRoot.value);
  }
  themeObserver = new MutationObserver(render);
  themeObserver.observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
  window.addEventListener(timezonePreferenceEvent, render);
  window.addEventListener('resize', resizeChart, { passive: true });
  const preferenceIdentity = chartPreferenceIdentity();
  void loadChartSeriesPreferences(preferenceIdentity, async () => {
    const response = await api.chartSeriesPreferences.get();
    return response.data.data;
  }).then((all) => {
    if (!chartRoot.value || chartPreferenceIdentity() !== preferenceIdentity) return;
    const remoteHidden = all[storageKey.value];
    if (!Array.isArray(remoteHidden)) return;
    hiddenSeries.value = writeHiddenChartSeries(browserStorage(), storageKey.value, remoteHidden, availableSeriesNames.value);
    render();
  });
});

// When history arrives after mount, Vue must first insert the conditional chart root.
// A post-flush watcher ensures ECharts initializes against the real DOM node.
watch(() => [props.series, props.events, props.min, props.max, props.expectedIntervalSeconds, storageKey.value], () => {
  hiddenSeries.value = readHiddenChartSeries(browserStorage(), storageKey.value, availableSeriesNames.value);
  const saved = cachedChartSeriesPreference(chartPreferenceIdentity(), storageKey.value);
  if (saved !== null) hiddenSeries.value = writeHiddenChartSeries(browserStorage(), storageKey.value, saved, availableSeriesNames.value);
  render();
}, { deep: true, flush: 'post' });

onBeforeUnmount(() => {
  window.removeEventListener('storage', onSeriesPreferenceStorage);
  window.removeEventListener(timezonePreferenceEvent, render);
  window.removeEventListener('resize', resizeChart);
  window.removeEventListener('keydown', onFullscreenKey);
  document.removeEventListener('fullscreenchange', onFullscreenChange);
  if (resizeFrame) cancelAnimationFrame(resizeFrame);
  resizeObserver?.disconnect();
  themeObserver?.disconnect();
  chart?.dispose();
  chart = undefined;
  chartReady.value = false;
});
</script>

<style scoped>
.telemetry-chart-card { min-width: 0; padding: 18px 20px 10px; container-name: telemetry-chart; container-type: inline-size; }
.telemetry-chart-card:fullscreen { width: 100vw; height: 100dvh; overflow: auto; display: flex; flex-direction: column; padding: 18px 22px; background: var(--surface, #fff); }
.telemetry-chart-card:fullscreen .telemetry-chart-canvas { flex: 1 1 auto; height: auto; min-height: 280px; }
.telemetry-chart-card.fullscreen-fallback { position: fixed; z-index: 9999; inset: 0; overflow: auto; display: flex; flex-direction: column; padding: 18px 22px; background: var(--surface, #fff); }
.telemetry-chart-card.fullscreen-fallback .telemetry-chart-canvas { flex: 1 1 auto; height: auto; min-height: 280px; }
.telemetry-chart-heading { display: flex; justify-content: space-between; gap: 16px; align-items: flex-start; }
.telemetry-chart-tools { display: grid; justify-items: end; gap: 7px; flex: 0 0 auto; }
.telemetry-chart-export { display: flex; align-items: flex-start; gap: 4px; }
.telemetry-chart-export button, .telemetry-chart-fullscreen { min-height: 28px; padding: 3px 7px; border: 1px solid var(--line, #d8deea); border-radius: 7px; color: var(--muted, #526075); background: var(--surface, #fff); font-size: 10px; font-weight: 650; cursor: pointer; }
.telemetry-chart-export button { min-width: 38px; }
.telemetry-chart-full-export { position: relative; }
.telemetry-chart-full-export summary { min-height: 28px; display: flex; align-items: center; padding: 3px 7px; border: 1px solid var(--line, #d8deea); border-radius: 7px; color: var(--muted, #526075); background: var(--surface, #fff); font-size: 10px; font-weight: 650; cursor: pointer; list-style: none; white-space: nowrap; }
.telemetry-chart-full-export summary::-webkit-details-marker { display: none; }
.telemetry-chart-full-export summary::after { content: '⌄'; margin-left: 5px; }
.telemetry-chart-full-export[open] summary::after { content: '⌃'; }
.telemetry-chart-full-export-menu { position: static; display: flex; gap: 4px; margin-top: 4px; padding: 5px; border: 1px solid var(--line, #d8deea); border-radius: 8px; background: var(--surface, #fff); }
.telemetry-chart-fullscreen { display: inline-flex; align-items: center; gap: 5px; }
.telemetry-chart-export button:hover:not(:disabled), .telemetry-chart-full-export summary:hover { color: var(--ink, #172033); background: var(--surface-muted, #f1f4f8); }
.telemetry-chart-export button:disabled { opacity: .5; cursor: not-allowed; }
.telemetry-chart-heading h3 { margin: 0; font-size: 15px; font-weight: 650; color: var(--ink, #172033); }
.telemetry-chart-heading p { margin: 5px 0 0; font-size: 12px; color: var(--muted, #748096); }
.telemetry-chart-meta { display: flex; align-items: center; gap: 8px; flex: 0 0 auto; }
.telemetry-chart-unit { padding: 3px 7px; border-radius: 999px; background: var(--surface-muted, #f1f4f8); color: var(--muted, #748096); font-size: 10px; white-space: nowrap; }
.telemetry-chart-count { color: var(--muted, #748096); font-size: 11px; white-space: nowrap; }
.telemetry-chart-sync { color: var(--muted, #748096); font-size: 10px; white-space: nowrap; }
.telemetry-chart-availability { display: flex; flex-wrap: wrap; gap: 6px 16px; margin: 0 0 3px; color: var(--muted, #748096); font-size: 11px; }
.telemetry-chart-canvas { width: 100%; height: 300px; }
.telemetry-chart-empty { height: 140px; display: grid; place-items: center; color: var(--muted, #748096); font-size: 13px; text-align: center; }
.telemetry-chart-invalid-data { margin: 0 14px 10px; padding: 8px 10px; border: 1px solid color-mix(in srgb, var(--warning, #b7791f) 28%, transparent); border-radius: 8px; background: color-mix(in srgb, var(--warning, #b7791f) 8%, transparent); color: var(--ink); font-size: 10px; }
@media (max-width: 600px) {
  .telemetry-chart-heading { flex-wrap: wrap; }
  .telemetry-chart-tools { grid-template-columns: auto auto; width: 100%; justify-items: start; align-items: center; }
  .telemetry-chart-card { padding: 14px 12px 8px; }
  .telemetry-chart-meta { flex-wrap: wrap; }
  .telemetry-chart-canvas { height: 248px; }
  .telemetry-chart-empty { height: 112px; }
}
@container telemetry-chart (max-width: 560px) {
  .telemetry-chart-heading { flex-wrap: wrap; }
  .telemetry-chart-heading > div:first-child { min-width: 0; flex: 1 1 100%; }
  .telemetry-chart-tools { display: flex; width: 100%; flex: 1 1 100%; flex-wrap: wrap; justify-content: space-between; justify-items: initial; align-items: center; }
  .telemetry-chart-meta { min-width: 0; flex: 1 1 100%; flex-wrap: wrap; justify-content: flex-start; }
  .telemetry-chart-count, .telemetry-chart-sync { white-space: normal; }
}
</style>
