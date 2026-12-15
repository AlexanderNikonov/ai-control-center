<template>
  <section class="page-view">
    <header class="page-heading">
      <div class="page-heading-copy">
        <p class="eyebrow">Службы Ubuntu</p>
        <h1 class="page-title">Системные сервисы</h1>
        <p class="page-description">Безопасный просмотр состояния ключевых компонентов платформы. История — за общий период панели.</p>
      </div>
      <div class="page-actions">
        <span class="updated-note">{{ updatedAt ? `Обновлено ${formatTime(updatedAt)}` : '' }}</span>
        <button class="button button-secondary" :disabled="loading" @click="refresh"><RefreshCw :size="15" :class="{ spinning: loading }" /> Обновить</button>
      </div>
    </header>
    <div class="alert alert-info"><ShieldCheck :size="17" /><span>Этот экран только читает статусы. Команды запуска и остановки служб через панель недоступны.</span></div>
    <div v-if="focusedUnit" class="alert alert-info service-focus" role="status">
      <span>История службы: <strong>{{ shortName(focusedUnit) }}</strong> · {{ rangeLabel }}</span>
      <button class="button button-secondary" type="button" @click="clearFocusedService">Показать все службы</button>
    </div>
    <div v-if="errorMessage" class="alert alert-error" role="alert"><TriangleAlert :size="17" />{{ errorMessage }}</div>
    <div v-if="historyError" class="alert alert-error" role="alert">{{ historyError }}</div>
    <div v-if="loading && !services.length" class="surface loading-state"><div><div class="spinner" /><span>Получаю статусы служб…</span></div></div>
    <div v-else-if="visibleServices.length" class="service-grid">
      <article v-for="service in visibleServices" :key="service.unit" class="service-card">
        <div>
          <h2 class="service-name">{{ service.name }}</h2>
          <p class="service-description">{{ service.description || service.unit }}</p>
        </div>
        <div class="service-state">
          <span class="status-badge" :class="statusClass(service.status)">{{ statusText(service.status) }}</span>
          <span class="service-enabled">{{ service.is_enabled ? 'Автозапуск включён' : 'Автозапуск не включён' }}</span>
        </div>
        <dl class="service-facts">
          <div><dt>PID процесса</dt><dd>{{ service.main_pid || '—' }}</dd></div>
          <div><dt>Активна с</dt><dd>{{ dateText(service.active_since) }}</dd></div>
          <div><dt>Время работы</dt><dd>{{ uptimeText(service.active_since) }}</dd></div>
          <div><dt>Перезапуски</dt><dd>{{ service.restart_count ?? '—' }}</dd></div>
          <div><dt>Память</dt><dd>{{ bytesText(service.memory_current_bytes) }}</dd></div>
          <div><dt>CPU-время с запуска</dt><dd>{{ cpuTimeText(service.cpu_usage_nsec) }}</dd></div>
        </dl>
      </article>
    </div>
    <div v-else-if="focusedUnit" class="surface loading-state">Состояние службы {{ shortName(focusedUnit) }} не получено из Host Agent.</div>
    <div v-else class="surface loading-state">Список служб пока недоступен.</div>
    <div v-if="serviceHistory.length" class="service-history-grid">
      <TelemetryLineChart title="Память служб" :subtitle="`Период: ${rangeLabel}; метки показывают время обнаружения перехода, не причинную связь`" unit="ГиБ" :series="memorySeries" :events="serviceChartEvents" :expected-interval-seconds="30" />
      <TelemetryLineChart title="CPU служб" :subtitle="`Период: ${rangeLabel}; доля одного ядра по CPUUsageNSec, метки — наблюдаемое время перехода`" unit="% одного ядра" :series="cpuSeries" :events="serviceChartEvents" :expected-interval-seconds="30" />
    </div>
    <section v-if="availabilityRows.length" class="surface availability-panel">
      <div class="section-heading"><div><h2>Время состояний за выбранный период</h2><p>Период: {{ rangeLabel }}. Между снимками до 90 секунд учитывается состояние предыдущего измерения. Более длинные пропуски остаются неизвестными; это оценка по периодическим наблюдениям, а не точная длительность отказа.</p></div></div>
      <div class="availability-grid">
        <article v-for="item in availabilityRows" :key="item.unit" class="availability-card">
          <strong>{{ shortName(item.unit) }}</strong>
          <dl>
            <div><dt>Время в состоянии «работает»</dt><dd>{{ durationText(item.active_seconds) }}</dd></div>
            <div><dt>Время вне состояния «работает»</dt><dd>{{ durationText(item.not_active_seconds) }}</dd></div>
            <div><dt>Покрытие наблюдениями</dt><dd>{{ item.coverage_percent.toLocaleString('ru-RU', { maximumFractionDigits: 1 }) }}%</dd></div>
            <div><dt>Неизвестный период</dt><dd>{{ durationText(item.missing_seconds + item.unknown_state_seconds) }}</dd></div>
          </dl>
          <div class="availability-meter" role="img" :aria-label="`Покрытие истории ${item.coverage_percent.toFixed(1)} процентов`"><span :style="{ width: `${Math.min(100, item.coverage_percent)}%` }" /></div>
          <small>{{ item.gap_intervals }} длинных пропусков · {{ item.sample_count }} снимков</small>
        </article>
      </div>
    </section>
    <section class="surface transition-panel">
      <div class="section-heading"><div><h2>Недавние изменения служб</h2><p>Переходы вычисляются по соседним снимкам Host Agent. Время — момент обнаружения; фактическое изменение могло произойти между опросами.</p></div></div>
      <div v-if="transitions.length" class="transition-list">
        <article v-for="(event, index) in transitions" :key="`${event.unit}-${event.observed_at}-${index}`" class="transition-row">
          <span class="transition-mark" :class="event.to_state === 'failed' ? 'transition-failed' : 'transition-neutral'"><TriangleAlert v-if="event.to_state === 'failed'" :size="15" /><RefreshCw v-else :size="15" /></span>
          <div class="transition-copy"><strong>{{ shortName(event.unit) }}</strong><span>{{ event.kind === 'state_change' ? `${statusText(event.from_state || 'unknown')} → ${statusText(event.to_state || 'unknown')}` : `Счётчик перезапусков вырос на ${event.restart_delta}` }} · окно между снимками {{ event.sample_gap_seconds }} с</span></div>
          <time :datetime="event.observed_at">{{ dateText(event.observed_at) }}</time>
        </article>
      </div>
      <div v-else class="transition-empty">За выбранный период переходов состояния или роста счётчика перезапусков не обнаружено.</div>
    </section>
  </section>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { RefreshCw, ShieldCheck, TriangleAlert } from 'lucide-vue-next';
import { useRoute, useRouter } from 'vue-router';
import api from '@/api/api';
import { formatDateTime, formatTime } from '@/utils/timezone.mjs';
import type { Service, TelemetryHistoryPoint } from '@/api/api';
import { getMonitorRefreshMs } from '@/utils/preferences';
import TelemetryLineChart, { type TelemetryChartSeries } from '@/components/TelemetryLineChart.vue';
import { serviceAvailability, systemdStateLabel } from '@/utils/serviceAvailability.mjs';
import { selectServiceTransitionChartEvents } from '@/utils/serviceTransitionChartEvents.mjs';
import { JOURNAL_SERVICE_UNITS } from '@/utils/journalEventNavigation.mjs';
import { resolveTelemetryPeriod, sharedTelemetryPeriodEvent, telemetryPeriodOptions, type SharedTelemetryPeriod, type TelemetryPeriodRange } from '@/utils/telemetryPeriod';
import { mergeTelemetryHistoryRows, nextTelemetryHistoryFrom } from '@/utils/incrementalTelemetryHistory.mjs';

const route = useRoute();
const router = useRouter();
const loading = ref(true);
const services = ref<Service[]>([]);
const serviceHistory = ref<TelemetryHistoryPoint[]>([]);
const transitions = ref<Array<{ unit: string; kind: 'state_change' | 'restart_count_increase'; from_state: string | null; to_state: string | null; restart_delta: number; sample_gap_seconds: number; observed_at: string }>>([]);
const updatedAt = ref<Date | null>(null);
const errorMessage = ref('');
const historyError = ref('');
let timer: ReturnType<typeof setInterval> | undefined;

function initialHistoryRange(): TelemetryPeriodRange {
  const savedPeriod = localStorage.getItem('telemetry_global_period') || '30m';
  const period = telemetryPeriodOptions.some(([value]) => value === savedPeriod) ? savedPeriod : '30m';
  if (period === 'custom') {
    const from = new Date(localStorage.getItem('telemetry_global_from') || '');
    const to = new Date(localStorage.getItem('telemetry_global_to') || '');
    if (Number.isFinite(from.getTime()) && Number.isFinite(to.getTime()) && from < to) return { from, to, period };
  }
  return resolveTelemetryPeriod(period);
}
const selectedRange = ref(initialHistoryRange());
const focusedUnit = computed(() => typeof route.query.unit === 'string' && JOURNAL_SERVICE_UNITS.includes(route.query.unit) ? route.query.unit : null);
const visibleServices = computed(() => focusedUnit.value ? services.value.filter(service => service.unit === focusedUnit.value) : services.value);
const rangeLabel = computed(() => telemetryPeriodOptions.find(([value]) => value === selectedRange.value.period)?.[1] || 'Выбранный период');

const statusText = (status: string): string => systemdStateLabel(status);
const statusClass = (status: string): string => status === 'active' ? 'status-active' : status === 'failed' ? 'status-failed' : 'status-inactive';
const palette = ['#3366cc', '#ea580c', '#059669', '#8b5cf6', '#db2777', '#0891b2', '#65a30d'];
const memorySeries = computed(() => computedSeries('memory_current_bytes', 1024 ** 3));
const cpuSeries = computed(() => computedCpuSeries());
const historyRange = ref({ from: selectedRange.value.from.getTime(), to: selectedRange.value.to.getTime() });
const availabilityRows = computed(() => serviceAvailability(serviceHistory.value, historyRange.value.from, historyRange.value.to, 90));
const serviceChartEvents = computed(() => selectServiceTransitionChartEvents(transitions.value, new Date(historyRange.value.from), new Date(historyRange.value.to), 8));

function computedSeries(field: string, divisor: number): TelemetryChartSeries[] {
  return serviceIds().map((unit, index) => ({
    name: shortName(unit), color: palette[index % palette.length],
    values: serviceHistory.value.filter(row => row.unit === unit).map(row => [row.sampled_at, finite(row[field]) === null ? null : finite(row[field])! / divisor] as [string, number | null]),
  }));
}
function computedCpuSeries(): TelemetryChartSeries[] {
  return serviceIds().map((unit, index) => {
    const rows = serviceHistory.value.filter(row => row.unit === unit).sort((a, b) => Date.parse(a.sampled_at) - Date.parse(b.sampled_at));
    const values: Array<[string, number | null]> = [];
    for (let cursor = 1; cursor < rows.length; cursor++) {
      const previous = finite(rows[cursor - 1].cpu_usage_nsec);
      const current = finite(rows[cursor].cpu_usage_nsec);
      const elapsed = (Date.parse(rows[cursor].sampled_at) - Date.parse(rows[cursor - 1].sampled_at)) / 1000;
      values.push([rows[cursor].sampled_at, previous !== null && current !== null && current >= previous && elapsed > 0 ? (current - previous) / elapsed / 10_000_000 : null]);
    }
    return { name: shortName(unit), color: palette[index % palette.length], values };
  });
}
function serviceIds(): string[] { return [...new Set(serviceHistory.value.map(row => String(row.unit)))]; }
function shortName(unit: string): string { return unit.replace('.service', '').replace('ai-', ''); }
function finite(value: unknown): number | null { const number = Number(value); return value === null || value === undefined || !Number.isFinite(number) ? null : number; }
function bytesText(value?: number | null): string { return value == null ? 'Недоступно' : `${(value / 1024 ** 3).toFixed(2)} ГиБ`; }
function cpuTimeText(value?: number | null): string { return value == null ? 'Недоступно' : `${(value / 1e9 / 3600).toFixed(2)} ч`; }
function durationText(value: number): string {
  const seconds = Math.max(0, Math.floor(value));
  if (seconds >= 3600) return `${Math.floor(seconds / 3600)} ч ${Math.floor((seconds % 3600) / 60)} мин`;
  if (seconds >= 60) return `${Math.floor(seconds / 60)} мин ${seconds % 60} с`;
  return `${seconds} с`;
}
function dateText(value?: string | null): string { if (!value) return 'Недоступно'; const date = new Date(value); return Number.isNaN(date.getTime()) ? 'Недоступно' : formatDateTime(date, { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' }); }
function uptimeText(value?: string | null): string {
  if (!value) return 'Недоступно';
  const start = Date.parse(value);
  if (!Number.isFinite(start) || start > Date.now()) return 'Недоступно';
  const minutes = Math.floor((Date.now() - start) / 60_000);
  const days = Math.floor(minutes / 1440);
  const hours = Math.floor((minutes % 1440) / 60);
  const remainder = minutes % 60;
  return days ? `${days} д ${hours} ч` : hours ? `${hours} ч ${remainder} мин` : `${remainder} мин`;
}

async function refresh() {
  loading.value = true;
  try {
    const response = await api.services.list();
    services.value = response.data.data;
    updatedAt.value = response.data.updated_at ? new Date(response.data.updated_at) : new Date();
    errorMessage.value = '';
  } catch (error) {
    console.error('Ошибка статусов служб:', error);
    errorMessage.value = 'Не удалось получить состояние системных служб.';
  } finally { loading.value = false; }
}
async function loadHistory(range: TelemetryPeriodRange, incremental = false): Promise<void> {
  if (!Number.isFinite(range.from.getTime()) || !Number.isFinite(range.to.getTime()) || range.from >= range.to) return;
  selectedRange.value = range;
  historyRange.value = { from: range.from.getTime(), to: range.to.getTime() };
  const historyFrom = incremental ? nextTelemetryHistoryFrom(serviceHistory.value, range.from) ?? range.from : range.from;
  const from = historyFrom.toISOString(); const to = range.to.toISOString();
  try {
    const historyRequest = focusedUnit.value
      ? api.telemetry.serviceHistory(focusedUnit.value, from, to, 2000)
      : api.telemetry.servicesHistory(from, to, 2000);
    const [history, transitionResponse] = await Promise.all([
      historyRequest,
      api.telemetry.serviceTransitions(from, to, 100, focusedUnit.value || undefined),
    ]);
    const rows = history.data.data || [];
    serviceHistory.value = incremental ? mergeTelemetryHistoryRows(serviceHistory.value, rows, range.from, ['unit']) : rows;
    transitions.value = transitionResponse.data.data || [];
    historyError.value = '';
  } catch (error) {
    console.error('Ошибка исторических данных служб:', error);
    serviceHistory.value = [];
    transitions.value = [];
    historyError.value = 'Не удалось загрузить историю служб за выбранный период.';
  }
}
function onSharedPeriod(event: Event): void {
  const detail = (event as CustomEvent<SharedTelemetryPeriod>).detail;
  const from = new Date(detail?.from || ''); const to = new Date(detail?.to || '');
  if (!detail || !telemetryPeriodOptions.some(([value]) => value === detail.period)
    || !Number.isFinite(from.getTime()) || !Number.isFinite(to.getTime()) || from >= to) return;
  selectedRange.value = { from, to, period: detail.period };
  void loadHistory(selectedRange.value);
}
function clearFocusedService(): void { void router.replace({ path: '/services', query: {} }); }
watch(focusedUnit, () => { void loadHistory(selectedRange.value); });
onMounted(() => {
  window.addEventListener(sharedTelemetryPeriodEvent, onSharedPeriod);
  void refresh();
  void loadHistory(selectedRange.value);
  timer = setInterval(() => {
    void refresh();
    if (selectedRange.value.period === 'live') void loadHistory(resolveTelemetryPeriod('live'), true);
  }, getMonitorRefreshMs());
});
onUnmounted(() => {
  if (timer) clearInterval(timer);
  window.removeEventListener(sharedTelemetryPeriodEvent, onSharedPeriod);
});
</script>

<style scoped>
.service-facts { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px 16px; margin: 18px 0 0; padding-top: 15px; border-top: 1px solid #e8ebf0; }
.service-card { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: start; }
.service-card > :first-child { min-width: 0; }
.service-card .service-facts { grid-column: 1 / -1; grid-template-columns: repeat(5, minmax(0, 1fr)); }
.service-facts div { min-width: 0; }
.service-facts dt { color: #64748b; font-size: 11px; }
.service-facts dd { margin: 4px 0 0; color: #1f2937; font-size: 12px; font-weight: 600; overflow-wrap: anywhere; }
.service-history-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; margin-top: 20px; }
.availability-panel { margin-top: 20px; padding: 18px; }
.availability-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 280px), 1fr)); gap: 12px; margin-top: 14px; }
.availability-card { min-width: 0; padding: 14px; border: 1px solid #e8ebf0; border-radius: 12px; }
.availability-card > strong { display: block; overflow-wrap: anywhere; }
.availability-card dl { display: grid; grid-template-columns: 1fr auto; gap: 8px 12px; margin: 12px 0; }
.availability-card dt, .availability-card dd, .availability-card small { font-size: 11px; }
.availability-card dt, .availability-card small { color: #64748b; }
.availability-card dd { margin: 0; font-weight: 600; text-align: right; }
.availability-meter { height: 6px; overflow: hidden; border-radius: 999px; background: #e8ebf0; }
.availability-meter span { display: block; height: 100%; background: #17865b; border-radius: inherit; }
.availability-card small { display: block; margin-top: 7px; }
.transition-panel { margin-top: 20px; padding: 18px; }
.service-focus { align-items: center; justify-content: space-between; gap: 12px; }
.section-heading h2 { margin: 0; font-size: 16px; }
.section-heading p { max-width: 760px; margin: 5px 0 0; color: #64748b; font-size: 12px; line-height: 1.5; }
.transition-list { display: grid; gap: 2px; margin-top: 12px; }
.transition-row { display: grid; grid-template-columns: 28px minmax(0, 1fr) auto; gap: 10px; align-items: center; padding: 10px 0; border-top: 1px solid #e8ebf0; }
.transition-mark { width: 26px; height: 26px; display: grid; place-items: center; border-radius: 50%; }
.transition-failed { color: #b91c1c; background: #fee2e2; }
.transition-neutral { color: #475569; background: #f1f5f9; }
.transition-copy { display: grid; gap: 3px; min-width: 0; font-size: 12px; }
.transition-copy strong { overflow-wrap: anywhere; }
.transition-copy span, .transition-row time, .transition-empty { color: #64748b; font-size: 11px; }
.transition-empty { padding-top: 12px; }
@media (max-width: 850px) { .service-history-grid { grid-template-columns: 1fr; } }
@media (max-width: 540px) { .service-card .service-facts { grid-template-columns: repeat(2, minmax(0, 1fr)); } .service-state { align-self: start; } .transition-panel, .availability-panel { padding: 14px; } .transition-row { grid-template-columns: 26px minmax(0, 1fr); } .transition-row time { grid-column: 2; } }
@media (max-width: 540px) { .service-focus { align-items: stretch; flex-direction: column; } .service-focus .button { width: 100%; justify-content: center; } }
</style>
