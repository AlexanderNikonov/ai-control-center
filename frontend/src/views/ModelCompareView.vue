<template>
  <section class="page-view">
    <header class="page-heading">
      <div class="page-heading-copy">
        <p class="eyebrow"><RouterLink to="/models" class="compare-back">Модели</RouterLink> / Аналитика</p>
        <h1 class="page-title">Сравнение моделей</h1>
        <p class="page-description">Сравнивайте сохранённые счётчики llama.cpp за один период. Содержимое запросов не собирается и не показывается.</p>
      </div>
      <div class="page-actions">
        <span class="updated-note">{{ updatedAt ? `Измерено ${formatTime(updatedAt)}` : '' }}</span>
        <button class="button button-secondary" :disabled="busy" @click="loadComparison(range)"><RefreshCw :size="15" :class="{ spinning: busy }" /> Обновить</button>
      </div>
    </header>

    <div v-if="errorMessage" class="alert alert-error" role="alert"><TriangleAlert :size="17" />{{ errorMessage }}</div>
    <div v-if="loading" class="surface loading-state"><div><div class="spinner" /><span>Загружаю каталог и измеренные истории…</span></div></div>
    <template v-else>
      <TelemetryPeriodControl v-model="period" storage-key="telemetry_history_period" :busy="busy" @apply="loadComparison" />
      <div v-if="invalidTimestampSamples || invalidTimestampEvents" class="alert alert-warning" role="status">Источник вернул некорректное время. Пропущено точек графиков: {{ invalidTimestampSamples }}; событий с недоступным временем: {{ invalidTimestampEvents }}.</div>
      <section class="surface compare-picker" aria-labelledby="compare-picker-title">
        <div class="compare-picker-heading">
          <div><h2 id="compare-picker-title">Модели для сравнения</h2><p>Выберите от двух до четырёх моделей. Цвет модели сохраняется между открытиями страницы.</p></div>
          <span>{{ selectedIds.length }} / 4</span>
        </div>
        <div class="compare-options">
          <label v-for="model in models" :key="model.model_id" class="compare-option" :class="{ 'compare-option-selected': selectedIds.includes(model.model_id) }">
            <input type="checkbox" :checked="selectedIds.includes(model.model_id)" :disabled="!selectedIds.includes(model.model_id) && selectedIds.length >= 4" @change="toggleModel(model.model_id)" />
            <span class="compare-color" :style="{ backgroundColor: color(model.model_id) }" />
            <span class="compare-option-copy"><strong>{{ model.display_name }}</strong><small>{{ model.model_id }}</small></span>
            <span class="compare-status">{{ statusLabel(model) }}</span>
          </label>
        </div>
      </section>

      <div v-if="selectedIds.length < 2" class="alert alert-info" role="status">Выберите не менее двух моделей для сравнения.</div>
      <template v-else>
        <div class="compare-summary metric-grid">
          <article v-for="model in selectedModels" :key="model.model_id" class="metric-card compare-summary-card">
            <span class="metric-label">{{ model.display_name }}</span>
            <div class="metric-value" :style="{ color: color(model.model_id) }">{{ currentState(model) }}</div>
            <div class="metric-subtitle">Контекст слота {{ tokens(model.context_per_slot) }} · {{ model.context_configured == null ? 'настройка недоступна' : `настроено ${tokens(model.context_configured)}` }}</div>
          </article>
        </div>
        <div class="compare-chart-grid">
          <TelemetryLineChart title="Prefill — агрегированная скорость" subtitle="Измеренные дельты токенов / времени llama.cpp; первая точка и сбросы счётчиков пропускаются" :series="rateSeries('prompt')" unit="токенов/с" :min="0" :expected-interval-seconds="expectedInterval" />
          <TelemetryLineChart title="Decode — агрегированная скорость" subtitle="Скорость на модель, не отдельного запроса или GPU; реальные пропуски остаются разрывами" :series="rateSeries('decode')" unit="токенов/с" :min="0" :expected-interval-seconds="expectedInterval" />
          <TelemetryLineChart title="Обработанные входные токены" subtitle="Изменение накопительного счётчика; сброс при перезапуске не считается полезной работой" :series="tokenSeries('prompt_tokens_total')" unit="токенов / интервал" :min="0" :expected-interval-seconds="expectedInterval" />
          <TelemetryLineChart title="Сгенерированные выходные токены" subtitle="Изменение накопительного счётчика по измеренным интервалам; без attribution к отдельному запросу" :series="tokenSeries('decode_tokens_total')" unit="токенов / интервал" :min="0" :expected-interval-seconds="expectedInterval" />
        </div>

        <section class="surface model-state-gantt" aria-labelledby="model-state-title">
          <div class="compare-section-heading">
            <div><h2 id="model-state-title">Наблюдавшиеся состояния моделей</h2><p>{{ stateTimelineNote }}</p></div>
            <RouterLink to="/models" class="text-link">Каталог →</RouterLink>
          </div>
          <div v-if="stateRows.some(row => row.segments.length)" class="state-timeline-list">
            <div v-for="row in stateRows" :key="row.model.model_id" class="state-timeline-row">
              <div class="state-timeline-label"><strong>{{ row.model.display_name }}</strong><small>{{ row.coveredSamples.toLocaleString('ru-RU') }} измерений состояния</small></div>
              <div class="state-timeline-track" :aria-label="`Наблюдавшиеся состояния ${row.model.display_name}`">
                <div v-for="(segment, index) in row.segments" :key="`${segment.sampled_at}-${index}`" class="state-timeline-bin" :style="{ left: `${segment.left_percent}%`, width: `${segment.width_percent}%` }" :title="stateSegmentTitle(segment)">
                  <i v-for="state in segment.states" :key="state.status" :style="{ width: `${state.share_percent}%`, backgroundColor: stateColor(state.status) }" />
                </div>
              </div>
            </div>
            <div class="state-timeline-axis"><span>{{ formatTime(range.from, { hour: '2-digit', minute: '2-digit' }) }}</span><span>{{ formatDateTime(new Date((range.from.getTime() + range.to.getTime()) / 2), { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' }) }}</span><span>{{ formatTime(range.to, { hour: '2-digit', minute: '2-digit' }) }}</span></div>
            <div class="state-legend" aria-label="Легенда состояний"><span v-for="state in stateLegend" :key="state.id"><i :style="{ backgroundColor: stateColor(state.id) }" />{{ state.label }}</span></div>
          </div>
          <div v-else class="compare-empty">Нет пригодных измерений состояния за выбранный период.</div>
          <p class="compare-footnote">Каждая отметка показывает только сохранённое наблюдение. Для агрегированных данных ширина обозначает временной интервал, а цветные доли — распределение фактических опросов внутри него; это не точное время переключения. Пропущенные интервалы остаются пустыми.</p>
        </section>

        <section class="surface compare-table-wrap" aria-labelledby="compare-table-title">
          <div class="compare-section-heading"><div><h2 id="compare-table-title">Сводка за выбранный период</h2><p>{{ formatDateTime(range.from) }} — {{ formatDateTime(range.to) }}</p></div><TableColumnChooser v-model="visibleCompareColumns" table="model_compare" :columns="compareColumns" /></div>
          <div class="compare-table-scroll"><table class="compare-table"><thead><tr><th v-if="hasCompareColumn('model')">Модель</th><th v-if="hasCompareColumn('status')">Статус</th><th v-if="hasCompareColumn('context')">Контекст слота</th><th v-if="hasCompareColumn('prefill')">Prefill, среднее / пик</th><th v-if="hasCompareColumn('decode')">Decode, среднее / пик</th><th v-if="hasCompareColumn('samples')">Точек истории</th><th v-if="hasCompareColumn('transitions')">Переходов</th></tr></thead>
            <tbody><tr v-for="model in selectedModels" :key="model.model_id"><th v-if="hasCompareColumn('model')"><span class="compare-color" :style="{ backgroundColor: color(model.model_id) }" />{{ model.display_name }}</th><td v-if="hasCompareColumn('status')">{{ statusLabel(model) }}</td><td v-if="hasCompareColumn('context')">{{ tokens(model.context_per_slot) }}</td><td v-if="hasCompareColumn('prefill')">{{ summaryText(summary(model.model_id, 'prompt')) }}</td><td v-if="hasCompareColumn('decode')">{{ summaryText(summary(model.model_id, 'decode')) }}</td><td v-if="hasCompareColumn('samples')">{{ historyData[model.model_id]?.samples.length.toLocaleString('ru-RU') ?? '—' }}</td><td v-if="hasCompareColumn('transitions')">{{ historyData[model.model_id]?.events.length.toLocaleString('ru-RU') ?? '—' }}</td></tr></tbody>
          </table></div>
          <p class="compare-footnote">Среднее и пик считаются только по измеренным точкам, без нулей для пропусков. При недостатке данных показывается «Недоступно».</p>
        </section>

        <section class="surface compare-events" aria-labelledby="compare-events-title">
          <div class="compare-section-heading"><div><h2 id="compare-events-title">Переходы состояний</h2><p>Фактические записи из model_lifecycle_events за выбранный период</p></div><span>{{ timeline.length }}</span></div>
          <ol v-if="timeline.length" class="compare-event-list"><li v-for="(event, index) in timeline" :key="`${event.model_id}-${event.observed_at}-${index}`"><span class="compare-color" :style="{ backgroundColor: color(event.model_id) }" /><time>{{ formatDate(event.observed_at) }}</time><strong>{{ event.display_name }}</strong><span>{{ event.from_status || 'Обнаружена' }} → {{ event.to_status }}</span></li></ol>
          <div v-else class="compare-empty">За выбранный период записанных переходов нет.</div>
        </section>
      </template>
    </template>
  </section>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { RouterLink } from 'vue-router';
import { RefreshCw, TriangleAlert } from 'lucide-vue-next';
import api from '@/api/api';
import { formatDateTime, formatTime } from '@/utils/timezone.mjs';
import type { ModelRuntimeSample, ModelTelemetry } from '@/api/api';
import TelemetryLineChart, { type TelemetryChartSeries } from '@/components/TelemetryLineChart.vue';
import TelemetryPeriodControl from '@/components/TelemetryPeriodControl.vue';
import TableColumnChooser from '@/components/TableColumnChooser.vue';
import { resolveTelemetryPeriod } from '@/utils/telemetryPeriod';
import { modelRatePoints, modelStateSegments, stableModelColor, summarizeRates } from '@/utils/modelComparison.mjs';
import { normalizeModelTelemetryTimestamp } from '@/utils/modelTelemetryTimestamp.mjs';
import { mergeTelemetryHistoryRows, nextTelemetryHistoryFrom } from '@/utils/incrementalTelemetryHistory.mjs';

interface ModelLifecycleEvent { event_type: string; from_status: string | null; to_status: string; observed_at: string; source: string }
interface ModelHistoryData {
  samples: ModelRuntimeSample[];
  events: ModelLifecycleEvent[];
  aggregation: 'raw' | 'rollup';
  resolutionSeconds: number;
}

const models = ref<ModelTelemetry[]>([]);
const compareColumns = [
  { id: 'model', label: 'Модель' }, { id: 'status', label: 'Статус' }, { id: 'context', label: 'Контекст слота' },
  { id: 'prefill', label: 'Prefill' }, { id: 'decode', label: 'Decode' }, { id: 'samples', label: 'Точек истории' },
  { id: 'transitions', label: 'Переходов' },
];
const visibleCompareColumns = ref(compareColumns.map((column) => column.id));
const hasCompareColumn = (id: string) => visibleCompareColumns.value.includes(id);
const selectedIds = ref<string[]>([]);
const historyData = ref<Record<string, ModelHistoryData>>({});
const loading = ref(true);
const busy = ref(false);
const errorMessage = ref('');
const updatedAt = ref<Date | null>(null);
const period = ref(localStorage.getItem('telemetry_history_period') || '1h');
const range = ref(resolveTelemetryPeriod(period.value));
let timer: ReturnType<typeof setInterval> | undefined;

const selectedModels = computed(() => selectedIds.value.map(id => models.value.find(model => model.model_id === id)).filter((model): model is ModelTelemetry => Boolean(model)));
const expectedInterval = computed(() => Math.max(15, ...selectedIds.value.map(id => historyData.value[id]?.resolutionSeconds ?? 15)));
const stateLegend = [
  { id: 'loaded', label: 'Загружена' }, { id: 'loading', label: 'Загружается' },
  { id: 'queued', label: 'В очереди' }, { id: 'unloading', label: 'Выгружается' },
  { id: 'unloaded', label: 'Выгружена' }, { id: 'load_error', label: 'Ошибка загрузки' },
];
const stateTimelineNote = computed(() => selectedIds.value.some(id => historyData.value[id]?.aggregation === 'rollup')
  ? 'Состояния восстановлены из сохранённых категориальных счётчиков с частотой источника 15 секунд.'
  : 'Каждый штрих — один снимок router; разрывы между измерениями не заполняются.');
const stateRows = computed(() => selectedModels.value.map(model => {
  const data = historyData.value[model.model_id];
  const segments = data ? modelStateSegments(data.samples as unknown as Array<Record<string, unknown>>, range.value.from.getTime(), range.value.to.getTime(), data.aggregation, 15) : [];
  return { model, segments, coveredSamples: segments.reduce((sum, segment) => sum + segment.observations, 0) };
}));
const invalidTimestampSamples = computed(() => selectedModels.value.reduce((sum, model) =>
  sum + (historyData.value[model.model_id]?.samples.filter(sample => normalizeModelTelemetryTimestamp(sample.sampled_at) === null).length ?? 0), 0));
const invalidTimestampEvents = computed(() => selectedModels.value.reduce((sum, model) =>
  sum + (historyData.value[model.model_id]?.events.filter(event => normalizeModelTelemetryTimestamp(event.observed_at) === null).length ?? 0), 0));
const timeline = computed(() => selectedModels.value
  .flatMap(model => (historyData.value[model.model_id]?.events ?? []).map(event => ({ ...event, model_id: model.model_id, display_name: model.display_name })))
  .sort((a, b) => {
    const aTime = normalizeModelTelemetryTimestamp(a.observed_at);
    const bTime = normalizeModelTelemetryTimestamp(b.observed_at);
    if (aTime === null) return bTime === null ? 0 : 1;
    if (bTime === null) return -1;
    return Date.parse(bTime) - Date.parse(aTime);
  }));

async function loadComparison(nextRange = range.value, incremental = false): Promise<void> {
  if (busy.value) return;
  busy.value = true;
  range.value = nextRange;
  try {
    const catalog = await api.models.list();
    models.value = catalog.data.data || [];
    const available = new Set(models.value.map(model => model.model_id));
    selectedIds.value = selectedIds.value.filter(id => available.has(id)).slice(0, 4);
    if (!selectedIds.value.length) {
      try {
        const saved = JSON.parse(localStorage.getItem('model_comparison_selection') || '[]');
        selectedIds.value = Array.isArray(saved) ? saved.filter((id): id is string => typeof id === 'string' && available.has(id)).slice(0, 4) : [];
      } catch { selectedIds.value = []; }
    }
    if (!selectedIds.value.length) {
      selectedIds.value = models.value.filter(model => model.status === 'loaded').slice(0, 4).map(model => model.model_id);
    }
    const results = await Promise.all(selectedIds.value.map(async (modelId) => {
      const previous = historyData.value[modelId]?.samples ?? [];
      const historyFrom = incremental ? nextTelemetryHistoryFrom(previous, nextRange.from, 15) ?? nextRange.from : nextRange.from;
      const [history, events] = await Promise.all([
        api.models.history(modelId, historyFrom, nextRange.to),
        api.models.events(modelId, nextRange.from, nextRange.to),
      ]);
      const incomingSamples = history.data.data || [];
      return [modelId, {
        samples: incremental ? mergeTelemetryHistoryRows(previous, incomingSamples, nextRange.from) : incomingSamples,
        events: events.data.data || [],
        aggregation: history.data.meta?.aggregation || 'raw',
        resolutionSeconds: history.data.meta?.resolution_seconds || 15,
      }] as const;
    }));
    historyData.value = Object.fromEntries(results);
    errorMessage.value = '';
    updatedAt.value = new Date();
  } catch {
    errorMessage.value = 'Не удалось прочитать сравниваемые истории. Проверьте доступность каталога и сохранённых измерений.';
  } finally {
    busy.value = false;
    loading.value = false;
  }
}

function toggleModel(modelId: string): void {
  if (selectedIds.value.includes(modelId)) {
    selectedIds.value = selectedIds.value.filter(id => id !== modelId);
  } else if (selectedIds.value.length < 4) {
    selectedIds.value = [...selectedIds.value, modelId];
  }
  localStorage.setItem('model_comparison_selection', JSON.stringify(selectedIds.value));
  void loadComparison(range.value);
}
function color(modelId: string): string { return stableModelColor(modelId); }
function statusLabel(model: ModelTelemetry): string {
  if (model.sample_age_seconds == null || model.sample_age_seconds > 60) return 'Устарела';
  return ({ loaded: Number(model.requests_processing || 0) > 0 ? 'Обрабатывает запрос' : 'Загружена', loading: 'Загружается', unloading: 'Выгружается', queued: 'Ожидает загрузки', unloaded: 'Выгружена', load_error: 'Ошибка загрузки', unknown: 'Неизвестно' } as Record<string, string>)[model.status] || 'Неизвестно';
}
function currentState(model: ModelTelemetry): string { return statusLabel(model); }
function stateColor(status: string): string {
  return ({ loaded: '#26986d', loading: '#d58a26', queued: '#bd8428', unloading: '#dc9a36', unloaded: '#8b95a5', load_error: '#c83e49', unknown: '#596fe0' } as Record<string, string>)[status] || '#596fe0';
}
function stateLabel(status: string): string {
  return ({ loaded: 'загружена', loading: 'загружается', queued: 'в очереди', unloading: 'выгружается', unloaded: 'выгружена', load_error: 'ошибка загрузки', unknown: 'неизвестно' } as Record<string, string>)[status] || status;
}
function stateSegmentTitle(segment: { sampled_at: string; observations: number; states: Array<{ status: string; count: number }> }): string {
  const distribution = segment.states.map(state => `${stateLabel(state.status)}: ${state.count}`).join(', ');
  return `${formatDate(segment.sampled_at)} · ${segment.observations} наблюдений · ${distribution}`;
}
function tokens(value: string | number | null): string { return value == null ? 'Недоступно' : `${Number(value).toLocaleString('ru-RU')} ток.`; }
function formatDate(value: string): string { return value ? formatDateTime(value) : 'Недоступно'; }
function ratePoints(modelId: string, kind: 'prompt' | 'decode') {
  const data = historyData.value[modelId];
  if (!data) return [];
  const tokenKey = kind === 'prompt' ? 'prompt_tokens_total' : 'decode_tokens_total';
  const secondsKey = kind === 'prompt' ? 'prompt_seconds_total' : 'decode_seconds_total';
  return modelRatePoints(data.samples as unknown as Array<Record<string, string | number | null>>, tokenKey, secondsKey, data.aggregation);
}
function rateSeries(kind: 'prompt' | 'decode'): TelemetryChartSeries[] {
  return selectedModels.value.map(model => ({
    name: model.display_name,
    color: color(model.model_id),
    values: ratePoints(model.model_id, kind).map(point => [point.sampled_at, point.value]),
  }));
}
function tokenSeries(metric: 'prompt_tokens_total' | 'decode_tokens_total'): TelemetryChartSeries[] {
  return selectedModels.value.map(model => {
    const data = historyData.value[model.model_id];
    let previous: number | null = null;
    const values = (data?.samples ?? []).flatMap(sample => {
      const sampledAt = normalizeModelTelemetryTimestamp(sample.sampled_at);
      if (sampledAt === null) {
        previous = null;
        return [];
      }
      const raw = sample[metric];
      const current = raw == null ? null : Number(raw);
      let value: number | null = null;
      if (data?.aggregation === 'rollup') {
        const delta = (sample as unknown as Record<string, string | number | null>)[`${metric}_delta`];
        const resets = (sample as unknown as Record<string, string | number | null>)[`${metric}_counter_resets`];
        value = delta != null && Number(resets) === 0 ? Number(delta) : null;
      } else if (current != null && Number.isFinite(current) && previous != null && current >= previous) {
        value = current - previous;
      }
      previous = current != null && Number.isFinite(current) ? current : null;
      return [[sampledAt, value] as [string, number | null]];
    });
    return { name: model.display_name, color: color(model.model_id), values };
  });
}
function summary(modelId: string, kind: 'prompt' | 'decode') { return summarizeRates(ratePoints(modelId, kind)); }
function summaryText(value: ReturnType<typeof summarizeRates>): string {
  if (!value.count || value.average == null || value.maximum == null) return 'Недоступно';
  return `${value.average.toLocaleString('ru-RU', { maximumFractionDigits: 1 })} / ${value.maximum.toLocaleString('ru-RU', { maximumFractionDigits: 1 })} ток./с`;
}

onMounted(() => {
  void loadComparison(range.value);
  timer = setInterval(() => { if (period.value === 'live' && document.visibilityState === 'visible') void loadComparison(resolveTelemetryPeriod('live'), true); }, 15_000);
});
onUnmounted(() => { if (timer) clearInterval(timer); });
</script>

<style scoped>
.compare-back { color: inherit; text-decoration: none; }
.compare-picker,.compare-table-wrap,.compare-events { min-width: 0; margin-bottom: 14px; padding: 16px; }
.model-state-gantt { min-width: 0; margin-bottom: 14px; padding: 16px; }
.compare-picker-heading,.compare-section-heading { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; }
.compare-picker-heading h2,.compare-section-heading h2 { margin: 0; color: var(--ink); font-size: 13px; }
.compare-picker-heading p,.compare-section-heading p { margin: 5px 0 0; color: var(--muted); font-size: 10px; line-height: 1.5; }
.compare-picker-heading > span,.compare-section-heading > span { flex: 0 0 auto; color: var(--muted); font-size: 10px; }
.compare-options { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 8px; margin-top: 14px; }
.compare-option { display: flex; min-width: 0; align-items: center; gap: 9px; padding: 10px; border: 1px solid var(--line); border-radius: 10px; cursor: pointer; }
.compare-option-selected { border-color: var(--primary); background: color-mix(in srgb, var(--primary) 5%, var(--surface)); }
.compare-option input { width: 15px; height: 15px; flex: 0 0 auto; accent-color: var(--primary); }
.compare-color { width: 9px; height: 9px; flex: 0 0 9px; border-radius: 50%; }
.compare-option-copy { display: grid; min-width: 0; gap: 3px; flex: 1; }
.compare-option-copy strong,.compare-option-copy small { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.compare-option-copy strong { color: var(--ink); font-size: 10px; }
.compare-option-copy small { color: var(--muted); font-size: 9px; }
.compare-status { color: var(--muted); font-size: 9px; }
.compare-summary { margin-bottom: 14px; }
.compare-summary-card .metric-value { font-size: clamp(14px,1.3vw,20px); }
.compare-summary-card .metric-subtitle { overflow-wrap: anywhere; }
.state-timeline-list { display: grid; gap: 12px; margin-top: 16px; }
.state-timeline-row { display: grid; grid-template-columns: minmax(140px,220px) minmax(0,1fr); align-items: center; gap: 12px; }
.state-timeline-label { display: grid; min-width: 0; gap: 4px; }
.state-timeline-label strong { color: var(--ink); font-size: 10px; overflow-wrap: anywhere; }
.state-timeline-label small { color: var(--muted); font-size: 9px; }
.state-timeline-track { position: relative; min-width: 0; height: 22px; overflow: hidden; border: 1px solid var(--line); border-radius: 6px; background: repeating-linear-gradient(90deg, transparent 0, transparent calc(25% - 1px), var(--line) calc(25% - 1px), var(--line) 25%); }
.state-timeline-bin { position: absolute; top: 0; bottom: 0; display: flex; min-width: 1px; overflow: hidden; border-right: 1px solid color-mix(in srgb, var(--surface) 70%, transparent); }
.state-timeline-bin i { display: block; min-width: 1px; height: 100%; }
.state-timeline-axis { display: flex; justify-content: space-between; gap: 8px; margin-left: clamp(152px, 17vw, 232px); color: var(--muted); font-size: 9px; }
.state-legend { display: flex; flex-wrap: wrap; gap: 8px 14px; }
.state-legend span { display: inline-flex; align-items: center; gap: 5px; color: var(--muted); font-size: 9px; }
.state-legend i { width: 8px; height: 8px; border-radius: 2px; }
.compare-chart-grid { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 14px; margin-bottom: 14px; }
.compare-table-wrap { padding-bottom: 12px; }
.compare-table-scroll { width: 100%; margin-top: 12px; overflow-x: auto; }
.compare-table { width: 100%; border-collapse: collapse; white-space: nowrap; }
.compare-table th,.compare-table td { padding: 10px 12px; border-bottom: 1px solid var(--line); color: var(--ink); font-size: 10px; text-align: left; }
.compare-table thead th { color: var(--muted); font-weight: 650; }
.compare-table tbody th { display: table-cell; font-weight: 650; }
.compare-table tbody th .compare-color { display: inline-block; margin-right: 8px; vertical-align: middle; }
.compare-footnote { margin: 10px 0 0; color: var(--muted); font-size: 9px; line-height: 1.5; }
.compare-event-list { display: grid; gap: 0; max-height: 420px; overflow: auto; margin: 10px 0 0; padding: 0; list-style: none; }
.compare-event-list li { display: grid; grid-template-columns: 10px minmax(135px,.8fr) minmax(130px,1fr) minmax(150px,1fr); align-items: center; gap: 10px; padding: 10px 2px; border-bottom: 1px solid var(--line); }
.compare-event-list time,.compare-event-list strong,.compare-event-list li > span:last-child { min-width: 0; color: var(--ink); font-size: 9px; overflow-wrap: anywhere; }
.compare-event-list time,.compare-event-list li > span:last-child { color: var(--muted); }
.compare-empty { display: grid; min-height: 110px; place-items: center; color: var(--muted); font-size: 10px; }
@media (max-width: 900px) { .compare-chart-grid,.compare-options { grid-template-columns: minmax(0,1fr); } }
@media (max-width: 600px) { .compare-picker,.compare-table-wrap,.compare-events,.model-state-gantt { padding: 13px; } .compare-option { align-items: flex-start; } .compare-status { max-width: 72px; text-align: right; } .state-timeline-row { grid-template-columns: minmax(0,1fr); gap: 6px; } .state-timeline-axis { margin-left: 0; } .compare-event-list li { grid-template-columns: 10px minmax(0,1fr); align-items: start; } .compare-event-list time,.compare-event-list strong,.compare-event-list li > span:last-child { grid-column: 2; } .compare-event-list .compare-color { grid-row: 1 / span 3; } }
</style>
