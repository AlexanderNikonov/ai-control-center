<template>
  <section class="page-view">
    <header class="page-heading">
      <div class="page-heading-copy">
        <p class="eyebrow"><RouterLink to="/models" class="back-link">Модели</RouterLink> / Аналитика</p>
        <h1 class="page-title">{{ model?.display_name || modelId }}</h1>
        <p class="page-description">{{ modelId }} · История llama.cpp сохраняет метрики и статусы, но не текст запросов, ответов или внутреннего рассуждения модели.</p>
      </div>
      <div class="page-actions"><span class="updated-note">{{ updatedAt ? `Измерено ${formatTime(updatedAt)}` : '' }}</span><button class="button button-secondary" :disabled="busy" @click="loadHistory(range)"><RefreshCw :size="15" :class="{ spinning: busy }" /> Обновить</button></div>
    </header>
    <div v-if="errorMessage" class="alert alert-error" role="alert"><TriangleAlert :size="17" />{{ errorMessage }}</div>
    <div v-if="loading" class="surface loading-state"><div><div class="spinner" /><span>Загружаю историю модели…</span></div></div>
    <template v-else-if="model">
      <div class="model-detail-status surface">
        <span class="model-detail-pill" :class="`model-status-${state}`"><span class="status-dot" />{{ statusLabel }}</span>
        <span>Контекст настройки: <strong>{{ tokens(model.context_configured) }}</strong></span>
        <span>Контекст слота: <strong>{{ tokens(model.context_per_slot) }}</strong></span>
        <span>Параллельность: <strong>{{ value(model.parallel_slots) }}</strong></span>
        <span>Слоты заняты: <strong>{{ value(model.active_slots) }}</strong></span>
        <span>Промпт в занятых слотах: <strong>{{ tokens(model.active_prompt_tokens) }}</strong></span>
        <span>Обработано / cache: <strong>{{ value(model.active_prompt_tokens_processed) }} / {{ value(model.active_prompt_tokens_cached) }}</strong></span>
        <span>Decode / бюджет ответа: <strong>{{ value(model.active_decode_tokens) }} / {{ value(model.active_output_budget_tokens) }}</strong></span>
      </div>
      <TelemetryPeriodControl v-model="period" storage-key="telemetry_history_period" :busy="busy" @apply="loadHistory" />
      <div class="history-meta surface"><span>{{ samples.length.toLocaleString('ru-RU') }} измерений</span><span>Интервал источника: 15 секунд</span><span>{{ displayedRange }}</span></div>
      <article class="surface model-duration-summary" aria-labelledby="model-duration-title">
        <div class="model-duration-heading"><div><h2 id="model-duration-title">Длительность наблюдавшихся состояний</h2><p>Сумма покрытых интервалов; пропуски телеметрии не считаются простоем.</p></div><span>Покрытие {{ observedDurationSummary.coveragePercent.toLocaleString('ru-RU', { maximumFractionDigits: 1 }) }}%</span></div>
        <div class="model-duration-grid">
          <div><span>Данных с временным покрытием</span><strong>{{ observedStateDuration(observedDurationSummary.coveredSeconds) }}</strong></div>
          <div><span>Модель загружена</span><strong>{{ observedStateDuration(observedDurationSummary.loadedSeconds) }}</strong></div>
          <div><span>Обработка запросов</span><strong>{{ workloadDuration(observedDurationSummary.servingSeconds) }}</strong></div>
          <div><span>Загружена без активного запроса</span><strong>{{ workloadDuration(observedDurationSummary.idleSeconds) }}</strong></div>
          <div><span>Загрузка</span><strong>{{ observedStateDuration(observedDurationSummary.stateSeconds.loading) }}</strong></div>
          <div><span>Ожидание / выгрузка / ошибка</span><strong>{{ observedStateDuration(observedDurationSummary.stateSeconds.queued + observedDurationSummary.stateSeconds.unloading + observedDurationSummary.stateSeconds.load_error) }}</strong></div>
        </div>
        <p class="model-duration-note">Источник: {{ historyMeta?.aggregation === 'rollup' ? 'доли реальных наблюдений маршрутизатора по агрегированным интервалам' : 'снимки маршрутизатора по фактической частоте опроса' }}. Обработка и простой разделяются только по исходному счётчику `requests_processing`; агрегаты для этой классификации не используются. Это измеренное покрытие, а не точное время работы процесса.</p>
      </article>
      <div v-if="historyMeta?.has_more" class="alert alert-info" role="status">Ответ ограничен {{ samples.length.toLocaleString('ru-RU') }} точками; выбранный диапазон показан не полностью.</div>
      <div v-if="invalidTimestampSamples || invalidTimestampEvents || invalidTimestampRequestBuckets" class="alert alert-warning" role="status">
        Источник вернул некорректное время. Пропущено точек истории: {{ invalidTimestampSamples }}; токеновых интервалов: {{ invalidTimestampRequestBuckets }}; событий с недоступным временем: {{ invalidTimestampEvents }}. Остальная история доступна.
      </div>
      <p v-if="chartEvents.length" class="model-chart-event-hint">Пунктирные отметки показывают переходы состояния модели в выбранном периоде.</p>
      <div class="model-chart-grid">
        <TelemetryLineChart title="Активные слоты и очередь" subtitle="Снимок llama.cpp; значение NULL означает недоступный источник" :series="series(['active_slots', 'requests_processing', 'requests_deferred'])" :events="chartEvents" unit="запросов" :min="0" :expected-interval-seconds="historyMeta?.resolution_seconds ?? 15" />
        <TelemetryLineChart title="Текущая обработка промпта" subtitle="Сумма числовых счётчиков только для слотов `is_processing=true`; содержимое не сохраняется" :series="series(['active_prompt_tokens', 'active_prompt_tokens_processed', 'active_prompt_tokens_cached'])" :events="chartEvents" unit="токенов" :min="0" :expected-interval-seconds="historyMeta?.resolution_seconds ?? 15" />
        <TelemetryLineChart title="Decode занятых слотов" subtitle="Текущее число сгенерированных токенов и сумма заданного output budget по занятым слотам" :series="series(['active_decode_tokens', 'active_output_budget_tokens'])" :events="chartEvents" unit="токенов" :min="0" :expected-interval-seconds="historyMeta?.resolution_seconds ?? 15" />
        <TelemetryLineChart title="Токены обработки" :subtitle="counterSubtitle" :series="series(['prompt_tokens_total', 'prompt_tokens_cached_total', 'decode_tokens_total'])" :events="chartEvents" unit="токенов" :min="0" :expected-interval-seconds="historyMeta?.resolution_seconds ?? 15" />
        <TelemetryLineChart title="Токены завершённых запросов" :subtitle="requestTokenSubtitle" :series="requestTokenSeries" :events="chartEvents" unit="токенов" :min="0" :expected-interval-seconds="requestTokenResolution" />
        <TelemetryLineChart title="Время обработки" :subtitle="counterSubtitle" :series="series(['prompt_seconds_total', 'decode_seconds_total'])" :events="chartEvents" unit="с" :min="0" :expected-interval-seconds="historyMeta?.resolution_seconds ?? 15" />
        <TelemetryLineChart title="Скорость Prefill" subtitle="Δ prompt tokens ÷ Δ prompt processing time между опросами; aggregate по модели, не скорость запроса/TTFT" :series="promptThroughputSeries" :events="chartEvents" unit="токенов/с" :min="0" :expected-interval-seconds="historyMeta?.resolution_seconds ?? 15" />
        <TelemetryLineChart title="Скорость Decode" subtitle="Δ output tokens ÷ Δ decode processing time между опросами; aggregate по модели, не по отдельному запросу" :series="decodeThroughputSeries" :events="chartEvents" unit="токенов/с" :min="0" :expected-interval-seconds="historyMeta?.resolution_seconds ?? 15" />
        <article class="surface model-event-card">
          <div class="model-event-heading"><div><h2>История состояний</h2><p>Переходы, наблюдённые в каталоге маршрутизатора</p></div><span>{{ events.length }}</span></div>
          <ol v-if="events.length" class="model-event-list"><li v-for="(event, index) in events" :key="`${event.observed_at}-${index}`"><span class="event-dot" /><div><strong>{{ eventLabel(event) }}</strong><time>{{ formatDate(event.observed_at) }}</time></div></li></ol>
          <div v-else class="model-event-empty">Переходы состояния пока не накопились.</div>
        </article>
      </div>
      <article class="surface model-runtime-config"><h2>Конфигурация обнаруженного экземпляра</h2><dl>
        <div><dt>Заявленный контекст модели</dt><dd>{{ tokens(model.native_context) }}</dd></div>
        <div><dt>Контекст в каталоге маршрутизатора</dt><dd>{{ tokens(model.context_length_catalog) }}</dd></div>
        <div><dt>Квантование GGUF</dt><dd>{{ model.quantization || 'Недоступно в каталоге' }}</dd></div>
        <div><dt>Архитектура</dt><dd>{{ model.catalog_metadata.model_architecture || 'Источник не сообщает' }}</dd></div>
        <div><dt>Количество параметров</dt><dd>{{ countValue(model.parameter_count) }}</dd></div>
        <div><dt>Размер из GGUF metadata</dt><dd>{{ byteSize(model.model_size_bytes) }}</dd></div>
        <div><dt>VRAM этой модели</dt><dd>Недоступно: GPU-снимки не связывают память с ID модели</dd></div>
        <div><dt>PID / холодная загрузка</dt><dd>Нет достоверного события экземпляра модели</dd></div>
        <div><dt>Тайминги отдельного запроса</dt><dd>Нет источника timings с привязкой к ID запроса</dd></div>
        <div><dt>Модальности</dt><dd>{{ modalitySummary }}</dd></div>
        <div><dt>Источник метаданных</dt><dd>{{ model.catalog_metadata.metadata_source || 'Источник не сообщает GGUF meta' }}</dd></div>
        <div><dt>Файл модели</dt><dd>{{ model.model_path || 'Источник не сообщил путь' }}</dd></div>
        <div><dt>Batch / Ubatch</dt><dd>{{ value(model.batch_size) }} / {{ value(model.ubatch_size) }}</dd></div>
        <div><dt>GPU устройства</dt><dd>{{ list(model.configuration.devices) }}</dd></div>
        <div><dt>Tensor split</dt><dd>{{ list(model.configuration.tensor_split) }}</dd></div>
        <div><dt>KV-cache K / V</dt><dd>{{ model.configuration.cache_type_k || '—' }} / {{ model.configuration.cache_type_v || '—' }}</dd></div>
        <div><dt>Режим рассуждения</dt><dd>{{ model.configuration.reasoning_effort || 'не сообщён' }} · бюджет {{ value(model.configuration.reasoning_budget) }}</dd></div>
        <div><dt>Последнее наблюдение</dt><dd>{{ model.sampled_at ? formatDate(model.sampled_at) : 'Недоступно' }}</dd></div>
      </dl></article>
    </template>
    <div v-else class="surface loading-state">Модель не найдена в текущем динамическом каталоге маршрутизатора.</div>
  </section>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { RouterLink, useRoute } from 'vue-router';
import { RefreshCw, TriangleAlert } from 'lucide-vue-next';
import api from '@/api/api';
import { formatDateTime, formatTime } from '@/utils/timezone.mjs';
import type { LlmRequestTokenUsageBucket, ModelRuntimeSample, ModelTelemetry } from '@/api/api';
import TelemetryLineChart, { type TelemetryChartSeries } from '@/components/TelemetryLineChart.vue';
import TelemetryPeriodControl from '@/components/TelemetryPeriodControl.vue';
import { resolveTelemetryPeriod } from '@/utils/telemetryPeriod';
import { selectModelLifecycleChartEvents } from '@/utils/modelLifecycleChartEvents.mjs';
import { normalizeModelTelemetryTimestamp } from '@/utils/modelTelemetryTimestamp.mjs';
import { normalizeModelRequestTokenBuckets } from '@/utils/modelRequestTokenBuckets.mjs';
import { mergeTelemetryHistoryRows, nextTelemetryHistoryFrom } from '@/utils/incrementalTelemetryHistory.mjs';
import { modelObservedDurations } from '@/utils/modelObservedDurations.mjs';

const route = useRoute();
const modelId = computed(() => String(route.params.modelId || ''));
const modalitySummary = computed(() => {
  const input = Array.isArray(model.value?.catalog_metadata.input_modalities) ? model.value.catalog_metadata.input_modalities.join(', ') : '';
  const output = Array.isArray(model.value?.catalog_metadata.output_modalities) ? model.value.catalog_metadata.output_modalities.join(', ') : '';
  return input || output ? `вход: ${input || '—'}; выход: ${output || '—'}` : 'Недоступно';
});
const model = ref<ModelTelemetry | null>(null);
const samples = ref<ModelRuntimeSample[]>([]);
const requestTokenHistory = ref<LlmRequestTokenUsageBucket[]>([]);
const requestTokenResolution = ref(60);
const requestTokenSourceAvailable = ref(true);
const events = ref<Array<{ event_type: string; from_status: string | null; to_status: string; observed_at: string; source: string }>>([]);
const loading = ref(true);
const busy = ref(false);
const errorMessage = ref('');
const updatedAt = ref<Date | null>(null);
const period = ref(localStorage.getItem('telemetry_history_period') || '1h');
const range = ref(resolveTelemetryPeriod(period.value));
const historyMeta = ref<{ has_more?: boolean; aggregation?: 'raw' | 'rollup'; resolution_seconds?: number } | null>(null);
let timer: ReturnType<typeof setInterval> | undefined;
const state = computed(() => model.value?.sample_age_seconds == null || model.value.sample_age_seconds > 60 ? 'unknown' : model.value.status);
const statusLabel = computed(() => ({ loaded: Number(model.value?.requests_processing || 0) > 0 ? 'Обрабатывает запрос' : 'Загружена', loading: 'Загружается', unloading: 'Выгружается', queued: 'Ожидает загрузки', unloaded: 'Выгружена', load_error: 'Ошибка загрузки', unknown: 'Состояние неизвестно' } as Record<string, string>)[state.value] || 'Состояние неизвестно');
const displayedRange = computed(() => `${formatDateTime(range.value.from)} — ${formatDateTime(range.value.to)}`);
const observedDurationSummary = computed(() => modelObservedDurations(
  samples.value as unknown as Array<Record<string, unknown>>,
  range.value.from.getTime(), range.value.to.getTime(),
  historyMeta.value?.aggregation ?? 'raw', historyMeta.value?.aggregation === 'rollup' ? historyMeta.value.resolution_seconds ?? 15 : 15,
));
const counterSubtitle = computed(() => historyMeta.value?.aggregation === 'rollup'
  ? `Изменение счётчика за интервал ${historyMeta.value.resolution_seconds ?? '—'} с; сбросы не суммируются.`
  : 'Накопительный счётчик процесса; сброс при перезапуске не маскируется.');
const promptThroughputSeries = computed(() => counterRateSeries('prompt_tokens_total', 'prompt_seconds_total', 'Prefill · aggregate', '#d78542'));
const decodeThroughputSeries = computed(() => counterRateSeries('decode_tokens_total', 'decode_seconds_total', 'Decode · aggregate', '#2a9c8a'));
const requestTokenSubtitle = computed(() => {
  if (!requestTokenSourceAvailable.value) return 'Журнал запросов временно недоступен; сведения не восстанавливаются из агрегированных счётчиков модели.';
  const prompt = requestTokenHistory.value.reduce((sum, bucket) => sum + bucket.prompt_token_request_count, 0);
  const completion = requestTokenHistory.value.reduce((sum, bucket) => sum + bucket.completion_token_request_count, 0);
  return `Только upstream SSE usage для этой модели; измерено ${prompt.toLocaleString('ru-RU')} вход. / ${completion.toLocaleString('ru-RU')} выход. запросов. Пропуски не трактуются как ноль; кэш — часть входных токенов.`;
});
const requestTokenSeries = computed<TelemetryChartSeries[]>(() => [
  { name: 'Входные · запросы', color: '#2563eb', values: normalizedRequestTokenBuckets.value.buckets.map(bucket => [bucket.bucket_at, bucket.prompt_tokens] as [string, number | null]) },
  { name: 'Выходные · запросы', color: '#7c3aed', values: normalizedRequestTokenBuckets.value.buckets.map(bucket => [bucket.bucket_at, bucket.completion_tokens] as [string, number | null]) },
  { name: 'Кэш входа · часть входных', color: '#0891b2', values: normalizedRequestTokenBuckets.value.buckets.map(bucket => [bucket.bucket_at, bucket.cached_prompt_tokens] as [string, number | null]) },
]);
const chartEvents = computed(() => selectModelLifecycleChartEvents(events.value, range.value.from, range.value.to));
const invalidTimestampSamples = computed(() => samples.value.filter(sample => normalizeModelTelemetryTimestamp(sample.sampled_at) === null).length);
const invalidTimestampEvents = computed(() => events.value.filter(event => normalizeModelTelemetryTimestamp(event.observed_at) === null).length);
const normalizedRequestTokenBuckets = computed(() => normalizeModelRequestTokenBuckets(requestTokenHistory.value));
const invalidTimestampRequestBuckets = computed(() => normalizedRequestTokenBuckets.value.invalidCount);

async function loadHistory(nextRange = range.value, incremental = false): Promise<void> {
  if (busy.value) return;
  busy.value = true;
  range.value = nextRange;
  try {
    const historyFrom = incremental ? nextTelemetryHistoryFrom(samples.value, nextRange.from, 15) ?? nextRange.from : nextRange.from;
    const [catalog, history, lifecycle, requestHistory] = await Promise.all([
      api.models.list(), api.models.history(modelId.value, historyFrom, nextRange.to), api.models.events(modelId.value, nextRange.from, nextRange.to),
      api.llmRequests.history({ from: nextRange.from.toISOString(), to: nextRange.to.toISOString(), per_page: 1, model_id: modelId.value })
        .then(response => ({ data: response.data.meta }))
        .catch(() => null),
    ]);
    model.value = catalog.data.data.find(item => item.model_id === modelId.value) || null;
    const incomingSamples = history.data.data || [];
    samples.value = incremental ? mergeTelemetryHistoryRows(samples.value, incomingSamples, nextRange.from) : incomingSamples;
    events.value = lifecycle.data.data || [];
    historyMeta.value = history.data.meta || null;
    requestTokenHistory.value = requestHistory?.data.token_usage_history ?? [];
    requestTokenResolution.value = requestHistory?.data.latency_resolution_seconds ?? 60;
    requestTokenSourceAvailable.value = requestHistory !== null;
    updatedAt.value = new Date();
    errorMessage.value = '';
  } catch {
    errorMessage.value = 'Не удалось получить историю модели. Источник или каталог временно недоступен.';
  } finally {
    busy.value = false;
    loading.value = false;
  }
}
function value(value: unknown): string { return value == null ? 'Недоступно' : Number(value).toLocaleString('ru-RU'); }
function tokens(value: unknown): string { return value == null ? 'Недоступно' : `${Number(value).toLocaleString('ru-RU')} токенов`; }
function countValue(value: unknown): string { return value == null ? 'Недоступно' : Number(value).toLocaleString('ru-RU'); }
function byteSize(value: unknown): string { return value == null ? 'Недоступно' : `${(Number(value) / 1024 ** 3).toLocaleString('ru-RU', { maximumFractionDigits: 2 })} GiB`; }
function duration(seconds: number): string {
  if (!Number.isFinite(seconds) || seconds < 0) return 'Недоступно';
  const total = Math.round(seconds);
  const hours = Math.floor(total / 3600);
  const minutes = Math.floor((total % 3600) / 60);
  const remainder = total % 60;
  return hours ? `${hours} ч ${minutes} мин` : minutes ? `${minutes} мин ${remainder} с` : `${remainder} с`;
}
function workloadDuration(seconds: number): string {
  if (historyMeta.value?.aggregation === 'rollup') return 'Недоступно для агрегированных данных';
  if (observedDurationSummary.value.workloadCoverageSeconds <= 0) return 'Нет измерений';
  return duration(seconds);
}
function observedStateDuration(seconds: number): string {
  if (observedDurationSummary.value.coveredSeconds <= 0) return 'Нет измерений';
  return duration(seconds);
}
function list(value: unknown): string { return Array.isArray(value) && value.length ? value.join(', ') : 'Не указано'; }
function formatDate(value: string): string { return value ? formatDateTime(value) : '—'; }
type RuntimeMetricKey = Exclude<keyof ModelRuntimeSample, 'sampled_at' | 'status'>;
function counterRateSeries(tokenKey: 'prompt_tokens_total' | 'decode_tokens_total', timeKey: 'prompt_seconds_total' | 'decode_seconds_total', name: string, color: string): TelemetryChartSeries[] {
  let previousTokens: number | null = null;
  let previousSeconds: number | null = null;
  const rollup = historyMeta.value?.aggregation === 'rollup';
  const values = samples.value.flatMap(sample => {
    const sampledAt = normalizeModelTelemetryTimestamp(sample.sampled_at);
    if (sampledAt === null) {
      previousTokens = null;
      previousSeconds = null;
      return [];
    }
    const metrics = sample as unknown as Record<string, string | number | null>;
    const tokenTotal = numeric(metrics[tokenKey]);
    const timeTotal = numeric(metrics[timeKey]);
    const tokenDelta = rollup ? numeric(metrics[`${tokenKey}_delta`]) : tokenTotal != null && previousTokens != null && tokenTotal >= previousTokens ? tokenTotal - previousTokens : null;
    const timeDelta = rollup ? numeric(metrics[`${timeKey}_delta`]) : timeTotal != null && previousSeconds != null && timeTotal >= previousSeconds ? timeTotal - previousSeconds : null;
    const tokenResets = rollup ? numeric(metrics[`${tokenKey}_counter_resets`]) : null;
    const timeResets = rollup ? numeric(metrics[`${timeKey}_counter_resets`]) : null;
    const resetSafe = !rollup || (tokenResets === 0 && timeResets === 0);
    const rate = resetSafe && tokenDelta != null && timeDelta != null && timeDelta > 0
      ? tokenDelta / timeDelta : null;
    previousTokens = tokenTotal;
    previousSeconds = timeTotal;
    return [[sampledAt, Number.isFinite(rate) ? rate : null] as [string, number | null]];
  });
  return [{ name, color, values }];
}
function numeric(value: unknown): number | null {
  if (typeof value !== 'number' && typeof value !== 'string') return null;
  const parsed = Number(value);
  return Number.isFinite(parsed) ? parsed : null;
}
function series(keys: RuntimeMetricKey[]) {
  const labels: Record<string, string> = { active_slots: 'Активные слоты', requests_processing: 'Обработка', requests_deferred: 'Ожидают', active_prompt_tokens: 'Промпт всего', active_prompt_tokens_processed: 'Промпт обработан', active_prompt_tokens_cached: 'Промпт из cache', active_decode_tokens: 'Decode токены', active_output_budget_tokens: 'Бюджет ответа', prompt_tokens_total: 'Входные токены', prompt_tokens_cached_total: 'Токены кэша', decode_tokens_total: 'Выходные токены', prompt_seconds_total: 'Время prefill', decode_seconds_total: 'Время decode' };
  const colors: Record<string, string> = { active_slots: '#5d6be8', requests_processing: '#24a278', requests_deferred: '#dc9a36', active_prompt_tokens: '#5974d9', active_prompt_tokens_processed: '#d78542', active_prompt_tokens_cached: '#8c67cf', active_decode_tokens: '#2a9c8a', active_output_budget_tokens: '#dc9a36', prompt_tokens_total: '#5974d9', prompt_tokens_cached_total: '#8c67cf', decode_tokens_total: '#2a9c8a', prompt_seconds_total: '#d78542', decode_seconds_total: '#7b63d1' };
  const counterKeys: RuntimeMetricKey[] = ['prompt_tokens_total', 'prompt_tokens_cached_total', 'decode_tokens_total', 'prompt_seconds_total', 'decode_seconds_total'];
  return keys.map(key => ({ name: labels[key], color: colors[key], values: samples.value.flatMap(sample => {
    const sampledAt = normalizeModelTelemetryTimestamp(sample.sampled_at);
    if (sampledAt === null) return [];
    const field = historyMeta.value?.aggregation === 'rollup' && counterKeys.includes(key) ? `${key}_delta` : key;
    const value = (sample as unknown as Record<string, string | number | null>)[field];
    return [[sampledAt, value == null ? null : Number(value)] as [string, number | null]];
  }) }));
}
function eventLabel(event: { event_type: string; from_status: string | null; to_status: string }): string { return `${event.from_status || 'Обнаружена'} → ${event.to_status}`; }
onMounted(() => { void loadHistory(range.value); timer = setInterval(() => { if (period.value === 'live') void loadHistory(resolveTelemetryPeriod('live'), true); }, 15_000); });
onUnmounted(() => { if (timer) clearInterval(timer); });
</script>

<style scoped>
.model-detail-status { display: flex; flex-wrap: wrap; align-items: center; gap: 12px 20px; margin-bottom: 14px; padding: 14px 16px; color: var(--muted); font-size: 10px; }
.model-duration-summary { margin: 0 0 14px; padding: 16px; }
.model-duration-heading { display: flex; align-items: flex-start; justify-content: space-between; gap: 14px; }
.model-duration-heading h2 { margin: 0; color: var(--ink); font-size: 13px; }
.model-duration-heading p,.model-duration-note { margin: 5px 0 0; color: var(--muted); font-size: 10px; line-height: 1.5; }
.model-duration-heading > span { flex: 0 0 auto; color: var(--muted); font-size: 10px; }
.model-duration-grid { display: grid; grid-template-columns: repeat(3,minmax(0,1fr)); gap: 10px; margin-top: 14px; }
.model-duration-grid > div { display: grid; gap: 5px; min-width: 0; padding: 10px; border: 1px solid var(--line); border-radius: 9px; }
.model-duration-grid span { color: var(--muted); font-size: 9px; }
.model-duration-grid strong { color: var(--ink); font-size: 13px; overflow-wrap: anywhere; }
.model-duration-note { margin-top: 12px; }
.history-meta { display: flex; flex-wrap: wrap; gap: 8px 20px; margin: -4px 0 12px; padding: 11px 14px; color: var(--muted); font-size: 10px; }
.history-meta span { overflow-wrap: anywhere; }
.model-detail-status strong { color: var(--ink); }
.model-detail-pill { display: inline-flex; align-items: center; gap: 6px; padding: 6px 9px; border-radius: 999px; background: #f0f3f8; color: #536176; font-weight: 680; }
.model-detail-pill .status-dot { width: 7px; height: 7px; flex-basis: 7px; background: currentColor; }
.model-detail-pill.model-status-loaded { color: #168253; background: #eaf8f1; }
.model-chart-grid { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 14px; }
.model-chart-event-hint { margin: 0 0 10px; color: var(--muted); font-size: 10px; }
.model-event-card,.model-runtime-config { min-width: 0; padding: 18px; }
.model-event-heading { display: flex; justify-content: space-between; gap: 12px; }
.model-event-heading h2,.model-runtime-config h2 { margin: 0; color: var(--ink); font-size: 14px; }
.model-event-heading p { margin: 5px 0 0; color: var(--muted); font-size: 10px; }
.model-event-heading > span { color: var(--muted); font-size: 11px; }
.model-event-list { display: grid; gap: 14px; margin: 18px 0 0; padding: 0; list-style: none; }
.model-event-list li { display: flex; gap: 10px; align-items: flex-start; }
.event-dot { width: 8px; height: 8px; margin-top: 4px; flex: 0 0 8px; border-radius: 50%; background: #6b63de; }
.model-event-list li div { display: grid; gap: 4px; min-width: 0; }
.model-event-list strong { color: var(--ink); font-size: 10px; overflow-wrap: anywhere; }
.model-event-list time { color: var(--muted); font-size: 9px; }
.model-event-empty { display: grid; min-height: 180px; place-items: center; color: var(--muted); font-size: 11px; }
.model-runtime-config { margin-top: 14px; }
.model-runtime-config dl { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 12px 22px; margin: 16px 0 0; }
.model-runtime-config dl > div { min-width: 0; display: grid; gap: 5px; }
.model-runtime-config dt { color: var(--muted); font-size: 9px; }
.model-runtime-config dd { margin: 0; color: var(--ink); font-size: 10px; overflow-wrap: anywhere; }
@media (max-width: 900px) { .model-chart-grid { grid-template-columns: minmax(0,1fr); } }
@media (max-width: 600px) { .model-detail-status { align-items: flex-start; flex-direction: column; gap: 10px; } .model-runtime-config dl { grid-template-columns: minmax(0,1fr); } .history-meta { display: grid; gap: 6px; } .model-duration-grid { grid-template-columns: repeat(2,minmax(0,1fr)); } }
</style>
