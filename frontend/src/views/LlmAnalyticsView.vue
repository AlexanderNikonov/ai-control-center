<template>
  <section class="page-view llm-analytics-view">
    <header class="page-heading">
      <div class="page-heading-copy">
        <p class="eyebrow">ИСКУССТВЕННЫЙ ИНТЕЛЛЕКТ / АНАЛИТИКА</p>
        <h1 class="page-title">Аналитика LLM</h1>
        <p class="page-description">Скорость обработки и генерации по сохранённым счётчикам llama.cpp. Скорости относятся к модели, а не к отдельной видеокарте.</p>
      </div>
      <button class="button button-secondary" :disabled="busy" @click="load(range)"><RefreshCw :size="15" :class="{ spinning: busy }" /> Обновить</button>
    </header>

    <div v-if="errorMessage" class="alert alert-error" role="alert"><TriangleAlert :size="17" />{{ errorMessage }}</div>
    <TelemetryPeriodControl v-model="period" storage-key="telemetry_llm_analytics_period" :busy="busy" @apply="load" />
    <section class="surface model-picker" aria-labelledby="model-picker-title">
      <div class="model-picker-heading"><div><h2 id="model-picker-title">Модели для сравнения</h2><p>До 8 моделей одновременно · состояние и измерения получены из маршрутизатора и истории</p></div><span>{{ selectedModels.length }} выбрано</span></div>
      <div v-if="models.length" class="model-picker-grid">
        <label v-for="model in models" :key="model.model_id" class="model-picker-option" :class="{ selected: selectedIds.includes(model.model_id), disabled: !selectedIds.includes(model.model_id) && selectedIds.length >= 8 }">
          <input type="checkbox" :checked="selectedIds.includes(model.model_id)" :disabled="busy || (!selectedIds.includes(model.model_id) && selectedIds.length >= 8)" @change="toggleModel(model.model_id)" />
          <span class="model-color-dot" :style="{ backgroundColor: stableModelColor(model.model_id) }" />
          <span class="model-picker-copy"><strong>{{ model.display_name }}</strong><small>{{ modelState(model) }} · {{ model.model_id }}</small></span>
        </label>
      </div>
      <div v-else-if="!busy" class="analytics-empty">Маршрутизатор пока не сообщил список моделей.</div>
    </section>

    <div class="analytics-summary-grid">
      <article class="surface analytics-stat"><span>Выбранные модели</span><strong>{{ selectedModels.length }}</strong><small>Из {{ models.length }} обнаруженных</small></article>
      <article class="surface analytics-stat"><span>Наблюдения скорости</span><strong>{{ rateSampleCount.toLocaleString('ru-RU') }}</strong><small>Измеренные интервалы выбранного периода</small></article>
      <article class="surface analytics-stat"><span>Запросы · все модели</span><strong>{{ requestSummary?.request_count?.toLocaleString('ru-RU') ?? 'Недоступно' }}</strong><small>{{ requestSummary ? `${requestSummary.error_count} с ошибкой` : 'История запросов недоступна' }}</small></article>
      <article class="surface analytics-stat"><span>Ожидание выделения GPU · все модели</span><strong>{{ duration(requestSummary?.avg_queue_wait_ms) }}</strong><small>Среднее по измеренным запросам; не время до первого токена</small></article>
      <article class="surface analytics-stat"><span>Первый вывод на стороне сервера · все модели</span><strong>{{ duration(requestSummary?.avg_first_output_ms) }}</strong><small>Начинается после выделения GPU; не время на стороне клиента</small></article>
    </div>

    <div v-if="requestError" class="alert alert-info" role="status">{{ requestError }} Графики счётчиков моделей продолжают работать.</div>
    <div v-if="historyError" class="alert alert-info" role="status">{{ historyError }}</div>
    <div v-if="loading" class="surface analytics-empty">Читаю историю моделей и запросов…</div>

    <div class="analytics-chart-grid">
      <TelemetryLineChart title="Обработка промпта (Prefill)" subtitle="Измеренные prompt tokens/s из дельт накопительных счётчиков; показатель агрегирован по модели" :series="rateSeries('prompt')" unit="ток./с" :min="0" :expected-interval-seconds="historyResolution" />
      <TelemetryLineChart title="Генерация (Decode)" subtitle="Измеренные output tokens/s из дельт llama.cpp; значение модели не распределяется по GPU" :series="rateSeries('decode')" unit="ток./с" :min="0" :expected-interval-seconds="historyResolution" />
      <TelemetryLineChart title="Контекст активного слота" subtitle="Показывается только при одном подтверждённом активном слоте; остальные точки оставлены пустыми" :series="contextSeries" unit="% контекста" :min="0" :max="100" :expected-interval-seconds="historyResolution" />
      <TelemetryLineChart title="Время ответа по запросам" subtitle="Все модели; среднее измеренных запросов за интервал. Отсчёт первого вывода начинается после выделения GPU запросу." :series="requestLatencySeries" unit="мс" :min="0" :expected-interval-seconds="requestResolution" />
    </div>

    <section class="surface analytics-table-card">
      <header><div><h2>Сводка по моделям</h2><p>Среднее и пик по валидным точкам; это статистика наблюдений, а не взвешенная пропускная способность сервера.</p></div><span>{{ updatedAt ? `Обновлено ${formatDateTime(updatedAt)}` : 'Нет измерений' }}</span></header>
      <div v-if="modelRows.length" class="analytics-table-wrap"><table><thead><tr><th>Модель</th><th>Состояние</th><th>Слоты</th><th>Контекст на слот</th><th>Обработка промпта: среднее / максимум</th><th>Генерация: среднее / максимум</th><th>Измерений</th></tr></thead><tbody>
        <tr v-for="row in modelRows" :key="row.model.model_id"><th><span class="model-color-dot" :style="{ backgroundColor: stableModelColor(row.model.model_id) }" />{{ row.model.display_name }}</th><td>{{ modelState(row.model) }}</td><td>{{ value(row.model.active_slots) }} / {{ value(row.model.parallel_slots) }}</td><td>{{ tokens(row.model.context_per_slot) }}</td><td>{{ rateText(row.prefill.average) }} / {{ rateText(row.prefill.maximum) }}</td><td>{{ rateText(row.decode.average) }} / {{ rateText(row.decode.maximum) }}</td><td>{{ row.pointCount.toLocaleString('ru-RU') }}</td></tr>
      </tbody></table></div>
      <div v-else class="analytics-empty">За выбранный период нет валидных измерений скорости для выбранных моделей.</div>
    </section>
  </section>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { RefreshCw, TriangleAlert } from 'lucide-vue-next';
import api, { type LlmRequestLatencyBucket, type LlmRequestHistoryResponse, type ModelRuntimeSample, type ModelTelemetry } from '@/api/api';
import TelemetryLineChart, { type TelemetryChartSeries } from '@/components/TelemetryLineChart.vue';
import TelemetryPeriodControl from '@/components/TelemetryPeriodControl.vue';
import { getMonitorRefreshMs } from '@/utils/preferences';
import { mergeTelemetryHistoryRows, nextTelemetryHistoryFrom } from '@/utils/incrementalTelemetryHistory.mjs';
import { modelRatePoints, stableModelColor, summarizeRates } from '@/utils/modelComparison.mjs';
import { activeSlotContextPercent, normalizeModelSelection, normalizeTelemetryTimestamp } from '@/utils/llmAnalytics.mjs';
import { formatDateTime } from '@/utils/timezone.mjs';
import { resolveTelemetryPeriod } from '@/utils/telemetryPeriod';

interface HistoryState { samples: ModelRuntimeSample[]; aggregation: 'raw' | 'rollup'; resolutionSeconds: number }
const period = ref(localStorage.getItem('telemetry_llm_analytics_period') || '1h');
const range = ref(resolveTelemetryPeriod(period.value));
const models = ref<ModelTelemetry[]>([]);
const selectedIds = ref<string[]>([]);
const histories = ref<Record<string, HistoryState>>({});
const latencyBuckets = ref<LlmRequestLatencyBucket[]>([]);
const requestSummary = ref<LlmRequestHistoryResponse['meta']['summary'] | null>(null);
const busy = ref(false);
const loading = ref(true);
const errorMessage = ref('');
const historyError = ref('');
const requestError = ref('');
const updatedAt = ref<Date | null>(null);
const historyResolution = ref(15);
const requestResolution = ref(60);
let timer: ReturnType<typeof setInterval> | undefined;

const selectedModels = computed(() => models.value.filter(model => selectedIds.value.includes(model.model_id)));
const rateSampleCount = computed(() => modelRows.value.reduce((sum, row) => sum + row.pointCount, 0));
const modelRows = computed(() => selectedModels.value.map(model => {
  const history = histories.value[model.model_id];
  const prefill = rates(history, 'prompt');
  const decode = rates(history, 'decode');
  const prefillSummary = summarizeRates(prefill);
  const decodeSummary = summarizeRates(decode);
  return { model, prefill: prefillSummary, decode: decodeSummary, pointCount: Math.max(prefillSummary.count, decodeSummary.count) };
}));
const contextSeries = computed<TelemetryChartSeries[]>(() => selectedModels.value.map(model => {
  const samples = histories.value[model.model_id]?.samples ?? [];
  return { name: model.display_name, color: stableModelColor(model.model_id), values: samples.map(sample => {
    return [timestamp(sample.sampled_at), activeSlotContextPercent(sample.active_slots, sample.context_per_slot, sample.active_prompt_tokens)] as [string, number | null];
  }) };
}));
const requestLatencySeries = computed<TelemetryChartSeries[]>(() => [
  { name: 'Первый вывод на стороне сервера', color: '#596fe0', values: latencyBuckets.value.map(bucket => [timestamp(bucket.bucket_at), number(bucket.first_output_avg_ms)]) },
  { name: 'Полная длительность на стороне сервера', color: '#df8b42', values: latencyBuckets.value.map(bucket => [timestamp(bucket.bucket_at), number(bucket.duration_avg_ms)]) },
]);

function rates(history: HistoryState | undefined, kind: 'prompt' | 'decode') {
  if (!history) return [];
  const tokenKey = kind === 'prompt' ? 'prompt_tokens_total' : 'decode_tokens_total';
  const timeKey = kind === 'prompt' ? 'prompt_seconds_total' : 'decode_seconds_total';
  return modelRatePoints(history.samples as unknown as Array<Record<string, string | number | null>>, tokenKey, timeKey, history.aggregation);
}
function rateSeries(kind: 'prompt' | 'decode'): TelemetryChartSeries[] {
  return selectedModels.value.map(model => ({ name: model.display_name, color: stableModelColor(model.model_id), values: rates(histories.value[model.model_id], kind).map(point => [timestamp(point.sampled_at), point.value]) }));
}
function number(value: unknown): number | null { if (value === null || value === undefined || value === '') return null; const parsed = Number(value); return Number.isFinite(parsed) ? parsed : null; }
function timestamp(value: string): string {
  return normalizeTelemetryTimestamp(value);
}
function value(raw: unknown): string { const parsed = number(raw); return parsed === null ? '—' : parsed.toLocaleString('ru-RU'); }
function tokens(raw: unknown): string { const parsed = number(raw); return parsed === null ? 'Недоступно' : `${parsed.toLocaleString('ru-RU')} ток.`; }
function duration(raw: number | null | undefined): string { return raw == null ? 'Недоступно' : `${raw.toLocaleString('ru-RU', { maximumFractionDigits: 0 })} мс`; }
function rateText(raw: number | null): string { return raw === null ? '—' : `${raw.toLocaleString('ru-RU', { maximumFractionDigits: 1 })} ток./с`; }
function modelState(model: ModelTelemetry): string {
  if (model.sample_age_seconds == null || model.sample_age_seconds > 60) return 'Устарела';
  return ({ loaded: Number(model.requests_processing || 0) > 0 ? 'Обрабатывает запрос' : 'Загружена', loading: 'Загружается', unloading: 'Выгружается', queued: 'Ожидает загрузки', unloaded: 'Выгружена', load_error: 'Ошибка загрузки', unknown: 'Неизвестно' } as Record<string, string>)[model.status] || 'Неизвестно';
}
function toggleModel(id: string): void {
  if (selectedIds.value.includes(id)) selectedIds.value = selectedIds.value.filter(value => value !== id);
  else if (selectedIds.value.length < 8) selectedIds.value = [...selectedIds.value, id];
  localStorage.setItem('llm_analytics_models', JSON.stringify(selectedIds.value));
  void load(range.value);
}
async function load(nextRange = range.value, incremental = false): Promise<void> {
  if (busy.value) return;
  busy.value = true; range.value = nextRange; historyError.value = ''; requestError.value = '';
  const [modelResult, requestResult] = await Promise.allSettled([
    api.models.list(),
    api.llmRequests.history({ from: nextRange.from.toISOString(), to: nextRange.to.toISOString(), per_page: 1 }),
  ]);
  if (modelResult.status === 'fulfilled') {
    models.value = modelResult.value.data.data ?? [];
    let stored: unknown = null;
    try { const raw = localStorage.getItem('llm_analytics_models'); stored = raw === null ? null : JSON.parse(raw) as unknown; } catch { stored = null; }
    const hasSavedSelection = Array.isArray(stored);
    const defaults = models.value.filter(model => model.status === 'loaded').slice(0, 4).map(model => model.model_id);
    if (!defaults.length) defaults.push(...models.value.slice(0, 4).map(model => model.model_id));
    selectedIds.value = normalizeModelSelection(stored, models.value.map(model => model.model_id), defaults, 8);
    if (!hasSavedSelection) localStorage.setItem('llm_analytics_models', JSON.stringify(selectedIds.value));
  } else {
    errorMessage.value = 'Не удалось получить фактический список моделей из маршрутизатора.';
    models.value = [];
    selectedIds.value = [];
  }
  const ids = [...selectedIds.value];
  const historyResults = await Promise.allSettled(ids.map(async id => {
    const previous = histories.value[id]?.samples ?? [];
    const historyFrom = incremental ? nextTelemetryHistoryFrom(previous, nextRange.from, 15) ?? nextRange.from : nextRange.from;
    const result = await api.models.history(id, historyFrom, nextRange.to, 2000);
    const rows = result.data.data ?? [];
    return [id, { samples: incremental ? mergeTelemetryHistoryRows(previous, rows, nextRange.from) : rows, aggregation: result.data.meta?.aggregation === 'rollup' ? 'rollup' : 'raw', resolutionSeconds: result.data.meta?.resolution_seconds ?? 15 } satisfies HistoryState] as const;
  }));
  const nextHistories = incremental ? { ...histories.value } : {};
  historyResults.filter((result): result is PromiseFulfilledResult<readonly [string, HistoryState]> => result.status === 'fulfilled').forEach(result => { nextHistories[result.value[0]] = result.value[1]; });
  histories.value = nextHistories;
  historyResolution.value = Math.max(5, ...Object.values(histories.value).map(history => history.resolutionSeconds));
  if (historyResults.some(result => result.status === 'rejected')) historyError.value = 'Часть историй моделей недоступна; отображаются только полученные измерения.';
  if (requestResult.status === 'fulfilled') {
    requestSummary.value = requestResult.value.data.meta.summary ?? null;
    latencyBuckets.value = requestResult.value.data.meta.latency_history ?? [];
    requestResolution.value = requestResult.value.data.meta.latency_resolution_seconds ?? 60;
  } else {
    requestSummary.value = null; latencyBuckets.value = [];
    requestError.value = 'Сводка и история задержек запросов временно недоступны.';
  }
  updatedAt.value = new Date();
  if (modelResult.status === 'fulfilled') errorMessage.value = '';
  busy.value = false; loading.value = false;
}
onMounted(() => { void load(range.value); timer = setInterval(() => { if (period.value === 'live' && document.visibilityState === 'visible') void load(resolveTelemetryPeriod('live'), true); }, getMonitorRefreshMs()); });
onUnmounted(() => { if (timer) clearInterval(timer); });
</script>

<style scoped>
.model-picker,.analytics-table-card { padding: 16px; }
.model-picker { margin-bottom: 14px; }
.model-picker-heading,.analytics-table-card > header { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; margin-bottom: 12px; }
.model-picker h2,.analytics-table-card h2 { margin: 0; font-size: 14px; }
.model-picker-heading p,.analytics-table-card header p { margin: 4px 0 0; color: var(--muted); font-size: 10px; }
.model-picker-heading > span,.analytics-table-card header > span { flex: 0 0 auto; color: var(--muted); font-size: 10px; }
.model-picker-grid { display: grid; grid-template-columns: repeat(auto-fit,minmax(min(100%,260px),1fr)); gap: 8px; }
.model-picker-option { min-width: 0; display: flex; align-items: flex-start; gap: 8px; padding: 10px; border: 1px solid var(--line); border-radius: 10px; cursor: pointer; }
.model-picker-option.selected { border-color: #9c9af2; background: color-mix(in srgb,var(--primary) 6%,var(--surface)); }
.model-picker-option.disabled { cursor: not-allowed; opacity: .55; }
.model-picker-option input { margin-top: 3px; accent-color: var(--primary); }
.model-color-dot { width: 9px; height: 9px; flex: 0 0 9px; margin-top: 4px; border-radius: 50%; }
.model-picker-copy { min-width: 0; display: grid; gap: 4px; }
.model-picker-copy strong { color: var(--ink); font-size: 11px; overflow-wrap: anywhere; }
.model-picker-copy small { color: var(--muted); font-size: 9px; overflow-wrap: anywhere; }
.analytics-summary-grid { display: grid; grid-template-columns: repeat(5,minmax(0,1fr)); gap: 10px; margin-bottom: 14px; }
.analytics-stat { min-width: 0; display: grid; gap: 6px; padding: 13px; }
.analytics-stat > span,.analytics-stat small { color: var(--muted); font-size: 9px; line-height: 1.4; }
.analytics-stat > strong { color: var(--ink); font-size: 18px; overflow-wrap: anywhere; }
.analytics-chart-grid { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 14px; margin-bottom: 14px; }
.analytics-table-card { min-width: 0; }
.analytics-table-wrap { width: 100%; overflow-x: auto; }
.analytics-table-wrap table { width: 100%; border-collapse: collapse; font-size: 10px; }
.analytics-table-wrap th,.analytics-table-wrap td { padding: 10px 9px; border-top: 1px solid var(--line); text-align: left; white-space: nowrap; }
.analytics-table-wrap th { color: var(--ink); font-weight: 650; }
.analytics-table-wrap td { color: var(--muted); }
.analytics-table-wrap tbody th { display: table-cell; }
.analytics-table-wrap tbody th .model-color-dot { display: inline-block; margin: 0 7px 0 0; vertical-align: middle; }
.analytics-empty { padding: 20px; color: var(--muted); font-size: 11px; text-align: center; }
@media (max-width: 1100px) { .analytics-summary-grid { grid-template-columns: repeat(3,minmax(0,1fr)); } }
@media (max-width: 700px) { .analytics-chart-grid { grid-template-columns: 1fr; } .analytics-summary-grid { grid-template-columns: repeat(2,minmax(0,1fr)); } }
@media (max-width: 420px) { .analytics-summary-grid { grid-template-columns: 1fr; } .model-picker-heading,.analytics-table-card > header { display: grid; } }
</style>
