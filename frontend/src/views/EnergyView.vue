<template>
  <section class="page-view">
    <header class="page-heading">
      <div class="page-heading-copy">
        <p class="eyebrow">МОНИТОРИНГ / ЭНЕРГИЯ</p>
        <h1 class="page-title">Энергопотребление</h1>
        <p class="page-description">Историческая оценка энергии по измеренной мощности видеокарт.</p>
      </div>
      <button class="button button-secondary" :disabled="busy" @click="load(range)"><RefreshCw :size="15" :class="{ spinning: busy }" /> Обновить</button>
    </header>

    <div v-if="errorMessage" class="alert alert-error" role="alert"><TriangleAlert :size="17" />{{ errorMessage }}</div>
    <div v-if="eventsUnavailable" class="alert alert-info" role="status">События для графиков сейчас недоступны; история энергопотребления остаётся доступной.</div>
    <TelemetryPeriodControl v-model="period" storage-key="telemetry_energy_period" :busy="busy" @apply="load" />
    <div v-if="report" class="energy-meta surface">
      <span>{{ report.summary?.sample_count.toLocaleString('ru-RU') ?? 0 }} измеренных интервалов</span>
      <span>Шаг источника около {{ meta?.source_interval_seconds ?? 5 }} с</span>
      <span>{{ meta?.resolution_seconds ? `Детализация ${meta.resolution_seconds} с` : 'Интервал между реальными точками' }}</span>
      <span>{{ rangeLabel }}</span>
    </div>

    <div class="energy-notice surface">
      <Info :size="17" />
      <p>Показана только энергия GPU. Это не полное потребление сервера из розетки. Пропущенные измерения не заполняются; покрытие и разрывы в данных отображаются отдельно.</p>
    </div>

    <div v-if="loading" class="surface loading-state"><div><div class="spinner" /><span>Загружаю измерения мощности…</span></div></div>
    <template v-else-if="report">
      <div class="energy-summary-grid">
        <article class="surface energy-summary-card"><span>Энергия GPU</span><strong>{{ report.summary?.gpu_energy_kwh == null ? 'Недоступно' : `${format(report.summary.gpu_energy_kwh, 3)} кВт·ч` }}</strong><small>Сумма по измеренным интервалам всех карт</small></article>
        <article class="surface energy-summary-card"><span>Средняя на одну GPU</span><strong>{{ report.summary?.average_measured_gpu_power_watts == null ? 'Недоступно' : `${format(report.summary.average_measured_gpu_power_watts, 1)} Вт` }}</strong><small>Взвешено по фактическому покрытию измерениями</small></article>
        <article class="surface energy-summary-card"><span>Покрытие периода</span><strong>{{ report.summary?.coverage_percent == null ? 'Недоступно' : `${format(report.summary.coverage_percent, 1)}%` }}</strong><small>{{ format(report.summary?.uncovered_seconds || 0, 0) }} GPU-секунд без измерений</small></article>
        <article class="surface energy-summary-card"><span>Во время атрибутированных LLM-запросов</span><strong>{{ report.summary?.llm_request_energy_wh == null ? 'Недоступно' : `${format(report.summary.llm_request_energy_wh, 3)} Вт·ч` }}</strong><small>По интервалу после получения GPU-слота; разрешение исходных samples около 5 с</small></article>
        <article class="surface energy-summary-card"><span>Вне атрибутированных LLM-запросов</span><strong>{{ report.summary?.outside_attributed_llm_energy_wh == null ? 'Недоступно' : `${format(report.summary.outside_attributed_llm_energy_wh, 3)} Вт·ч` }}</strong><small>Не означает простой: другие workloads и запросы без достаточных timing-данных не атрибутируются</small></article>
        <article class="surface energy-summary-card"><span>Выходные токены на GPU-энергию</span><strong>{{ report.summary?.output_tokens_per_llm_gpu_wh == null ? 'Недоступно' : `${format(report.summary.output_tokens_per_llm_gpu_wh, 1)} ток./Вт·ч` }}</strong><small>{{ report.summary?.measured_output_tokens == null ? 'Нет измеренного usage' : `${report.summary.measured_output_tokens.toLocaleString('ru-RU')} токенов из upstream usage` }}</small><small>Сводная оценка периода, не отдельного запроса</small></article>
        <article class="surface energy-summary-card tariff-card"><label for="energy-tariff">Тариф за кВт·ч</label><div><input id="energy-tariff" v-model="tariffInput" type="number" min="0" max="1000" step="0.01" inputmode="decimal" placeholder="Не задан" /><select v-model="currency" aria-label="Валюта тарифа"><option value="RUB">RUB ₽</option><option value="USD">USD $</option><option value="EUR">EUR €</option><option value="CNY">CNY ¥</option></select><button class="button button-secondary" :disabled="savingTariff || !validTariff" @click="saveTariff">{{ savingTariff ? 'Сохранение…' : 'Сохранить' }}</button></div><small>{{ estimatedCost }}</small></article>
      </div>

      <div v-if="report.summary?.sample_count" class="energy-chart-grid">
        <TelemetryLineChart title="Измеренная энергия GPU" subtitle="Ватт-часы за временной интервал; метки событий дают временной контекст, но не указывают на причинную связь" :series="totalSeries" :events="chartEvents" unit="Вт·ч" :min="0" :expected-interval-seconds="meta?.resolution_seconds ?? meta?.source_interval_seconds" />
        <TelemetryLineChart title="Энергия по видеокартам" subtitle="Цвета сохраняются в рамках текущего набора GPU; метки — только временной контекст" :series="gpuSeries" :events="chartEvents" unit="Вт·ч" :min="0" :expected-interval-seconds="meta?.resolution_seconds ?? meta?.source_interval_seconds" />
        <TelemetryLineChart v-if="report.summary?.llm_activity_coverage_gpu_seconds != null" title="Энергия и активность LLM-запросов" :subtitle="activitySubtitle" :series="activitySeries" unit="Вт·ч" :min="0" :expected-interval-seconds="meta?.activity_resolution_seconds ?? undefined" />
        <div v-else class="surface energy-activity-unavailable" role="status">{{ activityUnavailableMessage }}</div>
      </div>
      <div v-else class="surface energy-empty">За выбранный период нет валидных измерений мощности для интегрирования.</div>

      <section class="surface energy-table-card">
        <header><div><h2>По видеокартам</h2><p>GPU UUID — основной идентификатор; отсутствующие данные не считаются нулевой мощностью.</p></div><span>{{ report.gpus.length }} GPU</span></header>
        <div class="energy-gpu-grid">
          <article v-for="gpu in report.gpus" :key="gpu.gpu_uuid" class="energy-gpu-row">
            <div class="energy-gpu-title"><span class="gpu-color-dot" :style="{ backgroundColor: colorFor(gpu.gpu_index) }" /><strong>GPU {{ gpu.gpu_index }} · {{ gpu.gpu_name }}</strong></div>
            <code>{{ gpu.gpu_uuid }}</code>
            <div class="energy-gpu-metrics"><span><small>Энергия</small><strong>{{ gpu.energy_wh == null ? 'Недоступно' : `${format(gpu.energy_wh / 1000, 4)} кВт·ч` }}</strong></span><span><small>Средняя мощность</small><strong>{{ gpu.average_measured_power_watts == null ? 'Недоступно' : `${format(gpu.average_measured_power_watts, 1)} Вт` }}</strong></span><span><small>Покрытие</small><strong>{{ format(gpu.coverage_seconds, 0) }} / {{ durationSeconds }} с</strong></span><span><small>Пропуск</small><strong>{{ format(gpu.gap_seconds, 0) }} с</strong></span></div>
          </article>
        </div>
      </section>
    </template>
    <div v-else class="surface energy-empty">Источник телеметрии пока не предоставил данные.</div>
  </section>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { Info, RefreshCw, TriangleAlert } from 'lucide-vue-next';
import api, { type EnergyReport, type JournalEvent } from '@/api/api';
import { formatDateTime } from '@/utils/timezone.mjs';
import TelemetryLineChart from '@/components/TelemetryLineChart.vue';
import TelemetryPeriodControl from '@/components/TelemetryPeriodControl.vue';
import type { TelemetryChartSeries } from '@/components/TelemetryLineChart.vue';
import { resolveTelemetryPeriod } from '@/utils/telemetryPeriod';
import { selectTelemetryChartEvents } from '@/utils/telemetryChartEvents.mjs';

const period = ref(localStorage.getItem('telemetry_energy_period') || '24h');
const range = ref(resolveTelemetryPeriod(period.value));
const report = ref<EnergyReport | null>(null);
const journalEvents = ref<JournalEvent[]>([]);
const meta = ref<{ resolution_seconds?: number; source_interval_seconds?: number; method?: string; power_scope: 'gpu_only'; data_availability?: string; activity_attribution?: string; activity_method?: string; activity_resolution_seconds?: number | null; activity_unavailable_reason?: string | null; activity_max_range_seconds?: number } | null>(null);
const tariffInput = ref('');
const currency = ref('RUB');
const loading = ref(true);
const busy = ref(false);
const savingTariff = ref(false);
const errorMessage = ref('');
const eventsUnavailable = ref(false);
const durationSeconds = computed(() => Math.max(0, Math.round((range.value.to.getTime() - range.value.from.getTime()) / 1000)));
const rangeLabel = computed(() => `${formatDateTime(range.value.from)} — ${formatDateTime(range.value.to)}`);
const validTariff = computed(() => tariffInput.value !== '' && Number.isFinite(Number(tariffInput.value)) && Number(tariffInput.value) >= 0 && Number(tariffInput.value) <= 1000);
const estimatedCost = computed(() => {
  const energy = report.value?.summary?.gpu_energy_kwh;
  if (energy == null) return 'Стоимость не рассчитывается без измерений.';
  if (!validTariff.value) return 'Задайте тариф и валюту, чтобы рассчитать стоимость GPU.';
  return `Расчётная стоимость GPU: ${new Intl.NumberFormat('ru-RU', { style: 'currency', currency: currency.value }).format(energy * Number(tariffInput.value))}`;
});

const totalSeries = computed<TelemetryChartSeries[]>(() => [{
  name: 'Все измеренные GPU', color: '#596be3',
  values: (report.value?.series || []).map(point => [iso(point.sampled_at), point.energy_wh]),
}]);
const gpuSeries = computed<TelemetryChartSeries[]>(() => (report.value?.gpus || []).map(gpu => ({
  name: `GPU ${gpu.gpu_index}`, color: colorFor(gpu.gpu_index),
  values: (report.value?.series || []).map(point => [iso(point.sampled_at), point[gpu.gpu_uuid] == null ? null : Number(point[gpu.gpu_uuid])]),
})));
const activitySeries = computed<TelemetryChartSeries[]>(() => [
  { name: 'Во время LLM-запроса', color: '#596be3', values: (report.value?.series || []).map(point => [iso(point.sampled_at), point.llm_request_energy_wh]) },
  { name: 'Вне атрибутированных LLM-запросов', color: '#9aa3b2', values: (report.value?.series || []).map(point => [iso(point.sampled_at), point.outside_attributed_llm_energy_wh]) },
]);
const activitySubtitle = computed(() => meta.value?.activity_method === 'measured_rollup_energy_prorated_by_request_overlap'
  ? `Оценка: энергия измеренного временного интервала (${formatBucket(meta.value.activity_resolution_seconds)}) распределена пропорционально времени пересечения с завершёнными LLM-запросами; учитываются только интервалы с покрытием ≥90%. Это временная корреляция, не мощность конкретного процесса. Энергия без связи с запросом не означает простой.`
  : 'Классификация по пересечению завершённых начала и завершения выделенного GPU-слота с измеренными интервалами; энергия вне атрибутированных запросов не означает простой; неполные timing-данные также остаются вне атрибуции.');
const activityUnavailableMessage = computed(() => meta.value?.activity_unavailable_reason === 'range_exceeds_on_demand_attribution_limit'
  ? `Распределение энергии по LLM-запросам рассчитывается для диапазонов до ${formatBucket(meta.value.activity_max_range_seconds)}. Выберите более короткий период.`
  : 'Для выбранного диапазона сервер не подтвердил данные, необходимые для распределения энергии по LLM-запросам. Общая измеренная энергия и пропуски телеметрии показаны отдельно.');
const chartEvents = computed(() => selectTelemetryChartEvents(journalEvents.value, range.value.from, range.value.to, 8));

async function load(nextRange = range.value): Promise<void> {
  if (busy.value) return;
  busy.value = true;
  range.value = nextRange;
  journalEvents.value = [];
  eventsUnavailable.value = false;
  try {
    const [history, settings] = await Promise.all([
      api.telemetry.energyHistory(nextRange.from.toISOString(), nextRange.to.toISOString()),
      api.telemetry.energySettings(),
    ]);
    report.value = history.data.data;
    meta.value = history.data.meta;
    try {
      const eventResponse = await api.telemetry.journalEvents({ from: nextRange.from.toISOString(), to: nextRange.to.toISOString(), limit: 8 });
      journalEvents.value = eventResponse.data.data ?? [];
    } catch { journalEvents.value = []; eventsUnavailable.value = true; }
    const savedTariff = settings.data.data.tariff_per_kwh;
    tariffInput.value = savedTariff == null ? '' : String(savedTariff);
    currency.value = ['RUB', 'USD', 'EUR', 'CNY'].includes(String(settings.data.data.currency)) ? String(settings.data.data.currency) : 'RUB';
    errorMessage.value = '';
  } catch {
    errorMessage.value = 'Не удалось получить историю мощности GPU. Проверьте соединение и свежесть телеметрии.';
  } finally {
    busy.value = false;
    loading.value = false;
  }
}
async function saveTariff(): Promise<void> {
  if (!validTariff.value || savingTariff.value) return;
  savingTariff.value = true;
  try {
    await api.telemetry.updateEnergySettings(Number(tariffInput.value), currency.value);
    errorMessage.value = '';
  } catch {
    errorMessage.value = 'Тариф не удалось сохранить в настройках панели.';
  } finally {
    savingTariff.value = false;
  }
}
function format(value: number, digits = 2): string { return Number(value).toLocaleString('ru-RU', { minimumFractionDigits: digits, maximumFractionDigits: digits }); }
function formatBucket(seconds?: number | null): string {
  if (!Number.isFinite(seconds) || Number(seconds) <= 0) return 'недоступная детализация';
  const value = Number(seconds);
  if (value % 86400 === 0) return `${value / 86400} дн.`;
  if (value % 3600 === 0) return `${value / 3600} ч`;
  if (value % 60 === 0) return `${value / 60} мин`;
  return `${value} с`;
}
function iso(value: string): string {
  const timestamp = value.includes('T') ? value : value.replace(' ', 'T');
  const normalized = /(?:Z|[+-]\d{2}:\d{2})$/i.test(timestamp) ? timestamp : `${timestamp}Z`;
  const date = new Date(normalized);
  return Number.isNaN(date.getTime()) ? '' : date.toISOString();
}
function colorFor(index: number): string { return ['#596be3', '#24a278', '#e29b39', '#c6678b', '#5289bb', '#8d68cf', '#44a1a0', '#dc7856', '#7f8e42', '#725c7d'][index % 10]; }
onMounted(() => { void load(range.value); });
</script>

<style scoped>
.energy-meta { display: flex; flex-wrap: wrap; gap: 8px 18px; margin: -4px 0 12px; padding: 11px 14px; color: var(--muted); font-size: 10px; }
.energy-notice { display: flex; align-items: flex-start; gap: 9px; margin-bottom: 14px; padding: 12px 14px; color: var(--muted); }
.energy-notice svg { flex: 0 0 auto; color: #6471dc; margin-top: 1px; }
.energy-notice p { margin: 0; font-size: 11px; line-height: 1.55; }
.energy-summary-grid { display: grid; grid-template-columns: repeat(4,minmax(0,1fr)); gap: 12px; margin-bottom: 14px; }
.energy-summary-card { min-width: 0; display: grid; gap: 7px; padding: 16px; }
.energy-summary-card > span,.tariff-card label { color: var(--muted); font-size: 10px; font-weight: 650; }
.energy-summary-card > strong { color: var(--ink); font-size: 21px; overflow-wrap: anywhere; }
.energy-summary-card small { color: var(--muted); font-size: 9px; line-height: 1.45; }
.tariff-card > div { display: flex; align-items: center; gap: 6px; }
.tariff-card input,.tariff-card select { width: 100%; min-width: 0; height: 34px; padding: 0 8px; border: 1px solid var(--line); border-radius: 8px; background: var(--surface); color: var(--ink); font-size: 11px; }
.tariff-card .button { min-height: 34px; padding: 0 9px; white-space: nowrap; font-size: 10px; }
.energy-chart-grid { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 14px; }
.energy-empty { display: grid; min-height: 140px; place-items: center; padding: 20px; color: var(--muted); text-align: center; font-size: 12px; }
.energy-activity-unavailable { display: grid; min-height: 180px; place-items: center; padding: 20px; color: var(--muted); text-align: center; font-size: 12px; }
.energy-table-card { margin-top: 14px; padding: 18px; }
.energy-table-card > header { display: flex; justify-content: space-between; gap: 12px; margin-bottom: 14px; }
.energy-table-card h2 { margin: 0; color: var(--ink); font-size: 14px; }
.energy-table-card p { margin: 5px 0 0; color: var(--muted); font-size: 10px; }
.energy-table-card > header > span { color: var(--muted); font-size: 11px; }
.energy-gpu-grid { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 10px; }
.energy-gpu-row { min-width: 0; display: grid; gap: 7px; padding: 12px; border: 1px solid var(--line); border-radius: 11px; }
.energy-gpu-title { display: flex; align-items: center; gap: 8px; min-width: 0; color: var(--ink); font-size: 11px; }
.energy-gpu-title strong { overflow-wrap: anywhere; }
.gpu-color-dot { width: 9px; height: 9px; flex: 0 0 9px; border-radius: 50%; }
.energy-gpu-row code { color: var(--muted); font-size: 9px; overflow-wrap: anywhere; }
.energy-gpu-metrics { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 9px; }
.energy-gpu-metrics span { min-width: 0; display: grid; gap: 4px; }
.energy-gpu-metrics small { color: var(--muted); font-size: 9px; }
.energy-gpu-metrics strong { color: var(--ink); font-size: 10px; overflow-wrap: anywhere; }
@media (max-width: 1100px) { .energy-summary-grid { grid-template-columns: repeat(2,minmax(0,1fr)); } }
@media (max-width: 900px) { .energy-chart-grid { grid-template-columns: minmax(0,1fr); } }
@media (max-width: 600px) { .energy-summary-grid,.energy-gpu-grid { grid-template-columns: minmax(0,1fr); } .energy-table-card { padding: 14px; } .energy-meta { display: grid; gap: 6px; } }
</style>
