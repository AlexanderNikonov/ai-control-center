<template>
  <section class="page-view">
    <header class="page-heading">
      <div class="page-heading-copy">
        <p class="eyebrow">Сервер</p>
        <h1 class="page-title">Состояние системы</h1>
        <p class="page-description">Операционная система, процессор, память и свободное место.</p>
      </div>
      <span class="updated-note">{{ updatedAt ? `Обновлено ${formatTime(updatedAt)}` : '' }}</span>
    </header>

    <div v-if="errorMessage" class="alert alert-error" role="alert"><TriangleAlert :size="17" />{{ errorMessage }}</div>
    <div v-if="loading" class="surface loading-state"><div><div class="spinner" /><span>Загружаю сведения о системе…</span></div></div>
    <template v-else>
    <div class="system-grid">
      <article class="info-card">
        <h2>Сервер</h2>
        <div class="info-list">
          <div class="info-row"><span>Имя хоста</span><strong>{{ info.hostname || '—' }}</strong></div>
          <div class="info-row"><span>Операционная система</span><strong>{{ info.os || '—' }}</strong></div>
          <div class="info-row"><span>Версия ядра</span><strong>{{ info.kernel || '—' }}</strong></div>
          <div class="info-row"><span>Время работы</span><strong>{{ formatUptime(info.uptime) }}</strong></div>
        </div>
      </article>
      <article class="info-card">
        <h2>Процессор</h2>
        <div class="info-list">
          <div class="info-row"><span>Модель</span><strong>{{ info.cpu?.model || '—' }}</strong></div>
          <div class="info-row"><span>Ядра / потоки</span><strong>{{ info.cpu?.cores ?? '—' }} / {{ info.cpu?.threads ?? '—' }}</strong></div>
          <div class="info-row"><span>Загрузка</span><strong>{{ info.cpu?.usage == null ? '—' : `${info.cpu.usage}%` }}</strong></div>
          <div class="info-row"><span>Процессы / потоки ОС</span><strong>{{ info.process_count ?? '—' }} / {{ info.thread_count ?? '—' }}</strong></div>
          <div class="info-row"><span>События OOM Killer</span><strong>{{ formatCounter(info.vm_counters?.oom_kill_total) }}</strong></div>
          <div class="info-row"><span>Средняя нагрузка 1 / 5 / 15 мин</span><strong>{{ loadValue(info.load?.['1_minute']) }} / {{ loadValue(info.load?.['5_minutes']) }} / {{ loadValue(info.load?.['15_minutes']) }}</strong></div>
          <div class="info-row"><span>Пакет CPU</span><strong>{{ info.temperature == null ? 'Недоступен датчик' : `${info.temperature} °C` }}</strong></div>
        </div>
      </article>
      <article class="info-card">
        <h2>Оперативная память</h2>
        <div class="info-list">
          <div class="info-row"><span>Всего</span><strong>{{ formatBytes(info.memory?.total) }}</strong></div>
          <div class="info-row"><span>Использовано</span><strong>{{ formatBytes(info.memory?.used) }}</strong></div>
          <div class="info-row"><span>Доступно</span><strong>{{ formatBytes(info.memory?.available) }}</strong></div>
          <div class="info-row"><span>Swap</span><strong>{{ formatBytes(info.memory?.swap_used) }} / {{ formatBytes(info.memory?.swap_total) }}</strong></div>
        </div>
      </article>
      <article class="info-card">
        <h2>Дисковое пространство</h2>
        <div class="info-list">
          <div class="info-row"><span>Системный раздел · всего</span><strong>{{ formatBytes(info.disk?.root?.total) }}</strong></div>
          <div class="info-row"><span>Занято</span><strong>{{ formatBytes(info.disk?.root?.used) }}</strong></div>
          <div class="info-row"><span>Доступно</span><strong>{{ formatBytes(info.disk?.root?.free) }}</strong></div>
          <div class="info-row"><span>/srv/ai · доступно</span><strong>{{ formatBytes(info.disk?.ai?.free) }}</strong></div>
        </div>
      </article>
    </div>
    <article class="info-card network-interface-card">
      <div class="section-heading compact-heading"><div><h2>Сетевые интерфейсы</h2><p>Счётчики ошибок и потерь из `/proc/net/dev`</p></div></div>
      <div v-if="info.network_interfaces?.length" class="network-interface-grid">
        <div v-for="network in info.network_interfaces" :key="network.name" class="network-interface-item">
          <h3>{{ network.name }}</h3>
          <div class="info-row"><span>Адреса</span><strong>{{ network.addresses?.length ? network.addresses.join(', ') : 'Нет' }}</strong></div>
          <div class="info-row"><span>Состояние / carrier</span><strong>{{ network.oper_state ? networkStateText(network.oper_state) : 'Недоступно' }}{{ network.carrier == null ? '' : network.carrier ? ' · есть' : ' · нет' }}</strong></div>
          <div class="info-row"><span>Скорость линка</span><strong>{{ network.speed_mbps == null ? 'Недоступна' : `${formatCounter(network.speed_mbps)} Мбит/с` }}</strong></div>
          <div class="info-row"><span>Ошибки RX / потери</span><strong>{{ formatCounter(network.rx_errors_total) }} / {{ formatCounter(network.rx_dropped_total) }}</strong></div>
          <div class="info-row"><span>Ошибки TX / потери</span><strong>{{ formatCounter(network.tx_errors_total) }} / {{ formatCounter(network.tx_dropped_total) }}</strong></div>
        </div>
      </div>
      <p v-else class="network-empty">Нет доступных интерфейсов, кроме loopback.</p>
      <p class="network-source-note">IPv4 читается из fib_trie и сопоставляется с интерфейсом только при однозначном совпадении route; неоднозначные адреса опускаются. IPv6 читается из procfs. Host Agent сохраняет ограничение AF_UNIX, сетевые пакеты не перехватываются.</p>
    </article>
    <div class="section-heading system-history-heading">
      <div><h2>История системы</h2><p>Данные collector из MariaDB · шаг графиков {{ resolutionLabel }}</p></div>
      <span class="updated-note">{{ historyUpdatedAt ? `Измерено ${formatTime(historyUpdatedAt)}` : 'История пока недоступна' }}</span>
    </div>
    <TelemetryPeriodControl v-model="period" :busy="historyLoading" storage-key="telemetry_history_period" @apply="applyHistoryRange" />
    <div v-if="historyError" class="alert alert-error" role="alert"><TriangleAlert :size="17" />{{ historyError }}</div>
    <p v-if="transitionError" class="system-event-hint">История переходов сервисов временно недоступна; графики метрик остаются доступны.</p>
    <p v-if="systemChartEvents.length" class="system-event-hint">Пунктирные линии обозначают время обнаружения переходов сервисов по интервалам опроса, а не точное время события.</p>
    <div class="telemetry-chart-grid">
      <TelemetryLineChart title="Загрузка CPU" subtitle="Общий процент занятого процессорного времени" :series="cpuSeries" :events="systemChartEvents" unit="%" :min="0" :max="100" :expected-interval-seconds="resolutionSeconds" />
      <TelemetryLineChart title="Состав загрузки CPU" subtitle="User, system, idle, I/O wait и steal из /proc/stat" :series="cpuBreakdownSeries" :events="systemChartEvents" unit="%" :min="0" :max="100" :expected-interval-seconds="resolutionSeconds" />
      <TelemetryLineChart title="Температура CPU" subtitle="Пакетный датчик из Host Agent; NULL и пропуски остаются разрывами" :series="cpuTemperatureSeries" :events="systemChartEvents" unit="°C" :min="0" :expected-interval-seconds="resolutionSeconds" />
      <TelemetryLineChart title="Загрузка логических ядер" subtitle="Каждый ряд соответствует отдельному ядру" :series="coreSeries" :events="systemChartEvents" unit="%" :min="0" :max="100" :expected-interval-seconds="resolutionSeconds" />
      <TelemetryLineChart title="Частоты логических CPU" subtitle="Значения sysfs cpufreq; недоступные ядра остаются без данных" :series="coreFrequencySeries" :events="systemChartEvents" unit="МГц" :expected-interval-seconds="resolutionSeconds" />
      <TelemetryLineChart title="Температура физических ядер" subtitle="Датчики coretemp сопоставлены с первым логическим CPU каждого ядра" :series="coreTemperatureSeries" :events="systemChartEvents" unit="°C" :min="0" :expected-interval-seconds="resolutionSeconds" />
      <TelemetryLineChart title="Оперативная память" subtitle="Использование и доступная память" :series="memorySeries" :events="systemChartEvents" unit="ГиБ" :min="0" :expected-interval-seconds="resolutionSeconds" />
      <TelemetryLineChart title="Swap" subtitle="Фактически занятая память подкачки" :series="swapSeries" :events="systemChartEvents" unit="ГиБ" :min="0" :expected-interval-seconds="resolutionSeconds" />
      <TelemetryLineChart title="Обмен с Swap" subtitle="Приращение накопительных счётчиков страниц чтения и записи" :series="swapIoSeries" :events="systemChartEvents" unit="МиБ/с" :min="0" :expected-interval-seconds="resolutionSeconds" />
      <TelemetryLineChart title="События OOM Killer" subtitle="Накопительный счётчик ядра; рост показывает новые убийства процессов" :series="oomSeries" :events="systemChartEvents" unit="событий" :expected-interval-seconds="resolutionSeconds" />
      <TelemetryLineChart title="Сетевой трафик" subtitle="Входящий и исходящий трафик по интерфейсам" :series="networkSeries" :events="systemChartEvents" unit="МиБ/с" :min="0" :expected-interval-seconds="resolutionSeconds" />
      <TelemetryLineChart title="Ошибки и потери сети" subtitle="Приращения счётчиков между измерениями или за агрегированный временной интервал" :series="networkHealthSeries" :events="systemChartEvents" unit="пакетов" :expected-interval-seconds="resolutionSeconds" />
      <TelemetryLineChart title="Дисковый ввод-вывод" subtitle="Чтение и запись по устройствам" :series="diskSeries" :events="systemChartEvents" unit="МиБ/с" :expected-interval-seconds="resolutionSeconds" />
    </div>
    <div v-if="!historyLoading && !systemHistory.length" class="surface loading-state">За выбранный период нет сохранённых системных измерений. Пропущенные периоды не заполняются расчётными значениями.</div>
    </template>
  </section>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { TriangleAlert } from 'lucide-vue-next';
import api from '@/api/api';
import { formatTime } from '@/utils/timezone.mjs';
import type { TelemetryHistoryPoint } from '@/api/api';
import TelemetryLineChart, { type TelemetryChartSeries } from '@/components/TelemetryLineChart.vue';
import TelemetryPeriodControl from '@/components/TelemetryPeriodControl.vue';
import { getMonitorRefreshMs } from '@/utils/preferences';
import { resolveTelemetryPeriod, type TelemetryPeriodRange } from '@/utils/telemetryPeriod';
import { networkCounterDeltaSeries } from '@/utils/networkCounterDeltas.mjs';
import { selectServiceTransitionChartEvents } from '@/utils/serviceTransitionChartEvents.mjs';
import { mergeTelemetryHistoryRows, nextTelemetryHistoryFrom } from '@/utils/incrementalTelemetryHistory.mjs';

interface SystemInfo {
  hostname?: string; os?: string; kernel?: string; uptime?: number; temperature?: number | null;
  cpu?: { model?: string; cores?: number; threads?: number; usage?: number | null; user_percent?: number | null; system_percent?: number | null; idle_percent?: number | null; iowait_percent?: number | null; steal_percent?: number | null };
  process_count?: number | null; thread_count?: number | null; vm_counters?: { oom_kill_total?: number | null };
  network_interfaces?: Array<{ name: string; addresses?: string[]; oper_state?: string | null; carrier?: boolean | null; speed_mbps?: number | null; rx_errors_total?: number | null; rx_dropped_total?: number | null; tx_errors_total?: number | null; tx_dropped_total?: number | null }>;
  load?: { '1_minute'?: number; '5_minutes'?: number; '15_minutes'?: number };
  memory?: { total?: number; used?: number; available?: number; swap_total?: number; swap_used?: number };
  disk?: { root?: { total?: number; used?: number; free?: number }; ai?: { free?: number } };
}
const loading = ref(true);
const info = ref<SystemInfo>({});
const updatedAt = ref<Date | null>(null);
const errorMessage = ref('');
const historyLoading = ref(false);
const historyError = ref('');
const systemHistory = ref<TelemetryHistoryPoint[]>([]);
const serviceTransitions = ref<Array<{ unit: string; kind: 'state_change' | 'restart_count_increase'; observed_at: string }>>([]);
const transitionError = ref(false);
const coreHistory = ref<TelemetryHistoryPoint[]>([]);
const networkHistory = ref<TelemetryHistoryPoint[]>([]);
const diskHistory = ref<TelemetryHistoryPoint[]>([]);
const historyUpdatedAt = ref<Date | null>(null);
const period = ref(localStorage.getItem('telemetry_history_period') || '30m');
const selectedRange = ref(resolveTelemetryPeriod(period.value));
const resolutionSeconds = ref(5);
let timer: ReturnType<typeof setInterval> | undefined;
let lastTransitionRequestAt = 0;
let lastTransitionRangeKey = '';

const resolutionLabel = computed(() => resolutionSeconds.value < 60 ? '5 секунд' : resolutionSeconds.value < 3600 ? `${resolutionSeconds.value / 60} мин.` : resolutionSeconds.value < 86400 ? `${resolutionSeconds.value / 3600} ч.` : `${resolutionSeconds.value / 86400} дн.`);
const systemChartEvents = computed(() => selectServiceTransitionChartEvents(serviceTransitions.value, selectedRange.value.from, selectedRange.value.to, 8));
const cpuSeries = computed<TelemetryChartSeries[]>(() => [{ name: 'CPU', color: '#54a6ff', values: systemHistory.value.map(point => [point.sampled_at, numeric(point.cpu_usage_percent)]) }]);
const cpuBreakdownSeries = computed<TelemetryChartSeries[]>(() => [
  ['user', 'Пользовательская', '#54a6ff'], ['system', 'Системная', '#e99858'], ['idle', 'Простой', '#7ac78f'],
  ['iowait', 'Ожидание I/O', '#b08be3'], ['steal', 'Steal', '#e57788'],
].map(([key, name, color]) => ({ name, color, values: systemHistory.value.map(point => [point.sampled_at, numeric(point[`cpu_${key}_percent`])]) })));
const cpuTemperatureSeries = computed<TelemetryChartSeries[]>(() => [{ name: 'Пакет CPU', color: '#e57788', values: systemHistory.value.map(point => [point.sampled_at, numeric(point.cpu_temperature_c)]) }]);
const coreSeries = computed<TelemetryChartSeries[]>(() => {
  const grouped = new Map<number, TelemetryHistoryPoint[]>();
  coreHistory.value.forEach(point => { const core = Number(point.core_index); const rows = grouped.get(core) ?? []; rows.push(point); grouped.set(core, rows); });
  const palette = ['#54a6ff', '#e99858', '#7ac78f', '#b08be3', '#d2b553', '#56bdb1', '#e57788', '#829ac1'];
  return [...grouped.entries()].sort(([a], [b]) => a - b).map(([core, rows]) => ({ name: `Ядро ${core}`, color: palette[core % palette.length], values: rows.map(point => [point.sampled_at, numeric(point.usage_percent)]) }));
});
const perCoreSeries = (field: 'frequency_mhz' | 'temperature_c', colors: string[]): TelemetryChartSeries[] => {
  const grouped = new Map<number, TelemetryHistoryPoint[]>();
  coreHistory.value.forEach(point => { const core = Number(point.core_index); const rows = grouped.get(core) ?? []; rows.push(point); grouped.set(core, rows); });
  return [...grouped.entries()].sort(([a], [b]) => a - b).map(([core, rows]) => ({ name: `Ядро ${core}`, color: colors[core % colors.length], values: rows.map(point => [point.sampled_at, numeric(point[field])]) }));
};
const coreFrequencySeries = computed(() => perCoreSeries('frequency_mhz', ['#54a6ff', '#e99858', '#7ac78f', '#b08be3', '#d2b553', '#56bdb1']));
const coreTemperatureSeries = computed(() => perCoreSeries('temperature_c', ['#e57788', '#e99858', '#d2b553', '#b08be3', '#54a6ff', '#56bdb1']));
const memorySeries = computed<TelemetryChartSeries[]>(() => [
  { name: 'Занято', color: '#7a81ef', values: systemHistory.value.map(point => [point.sampled_at, gib(point.memory_used_bytes)]) },
  { name: 'Доступно', color: '#52b88a', values: systemHistory.value.map(point => [point.sampled_at, gib(point.memory_available_bytes)]) },
]);
const swapSeries = computed<TelemetryChartSeries[]>(() => [{ name: 'Занято', color: '#d7914f', values: systemHistory.value.map(point => [point.sampled_at, gib(point.swap_used_bytes)]) }]);
const swapIoSeries = computed<TelemetryChartSeries[]>(() => {
  const hostRows = systemHistory.value.map(point => ({ ...point, interface_name: 'Сервер' }));
  return networkCounterDeltaSeries(hostRows, [
    { field: 'swap_in_bytes_total', label: 'Чтение из Swap', color: '#54a6ff' },
    { field: 'swap_out_bytes_total', label: 'Запись в Swap', color: '#e99858' },
  ]).map(series => ({ ...series, values: series.values.map(([time, value]) => [time, value == null ? null : value / Math.max(1, numeric(systemHistory.value.find(point => point.sampled_at === time)?.bucket_seconds) ?? resolutionSeconds.value) / (1024 ** 2)]) }));
});
const oomSeries = computed<TelemetryChartSeries[]>(() => [{ name: 'OOM kills', color: '#e57788', values: systemHistory.value.map(point => [point.sampled_at, numeric(point.oom_kill_total)]) }]);
const networkSeries = computed(() => counterSeries(networkHistory.value, 'interface_name', 'rx_bytes_total', 'tx_bytes_total', 'Приём', 'Передача'));
const networkHealthSeries = computed(() => networkCounterDeltaSeries(networkHistory.value, [
  { field: 'rx_errors_total', label: 'RX ошибки', color: '#e57788' },
  { field: 'rx_dropped_total', label: 'RX потери', color: '#d7914f' },
  { field: 'tx_errors_total', label: 'TX ошибки', color: '#b08be3' },
  { field: 'tx_dropped_total', label: 'TX потери', color: '#56bdb1' },
]));
const diskSeries = computed(() => counterSeries(diskHistory.value, 'device_name', 'read_bytes_total', 'written_bytes_total', 'Чтение', 'Запись'));

const formatBytes = (bytes?: number | null): string => {
  if (bytes == null) return '—';
  if (bytes === 0) return '0 Б';
  const units = ['Б', 'КБ', 'МБ', 'ГБ', 'ТБ'];
  let value = bytes; let index = 0;
  while (value >= 1024 && index < units.length - 1) { value /= 1024; index++; }
  return `${value.toFixed(index > 1 ? 1 : 0)} ${units[index]}`;
};
const loadValue = (value?: number): string => value == null ? '—' : value.toFixed(2);
const formatCounter = (value?: number | null): string => value == null ? 'Недоступно' : new Intl.NumberFormat('ru-RU', { maximumFractionDigits: 0 }).format(value);
const networkStateText = (value: string): string => {
  const states: Record<string, string> = { up: 'Включён', down: 'Выключен', unknown: 'Неизвестно', dormant: 'Ожидает', lowerlayerdown: 'Нет нижнего линка', notpresent: 'Отсутствует' };
  return states[value] ?? 'Неизвестно';
};
const formatUptime = (seconds?: number): string => {
  if (seconds == null) return '—';
  const days = Math.floor(seconds / 86400);
  const hours = Math.floor((seconds % 86400) / 3600);
  const minutes = Math.floor((seconds % 3600) / 60);
  return days ? `${days} дн. ${hours} ч.` : `${hours} ч. ${minutes} мин.`;
};

async function refresh() {
  try {
    const response = await api.system.info();
    info.value = response.data.data;
    updatedAt.value = response.data.updated_at ? new Date(response.data.updated_at) : new Date();
    errorMessage.value = '';
  } catch (error) {
    console.error('Ошибка системной телеметрии:', error);
    errorMessage.value = 'Не удалось получить системную телеметрию.';
  } finally { loading.value = false; }
}
function numeric(value: unknown): number | null { if (typeof value !== 'number' && typeof value !== 'string') return null; const parsed = Number(value); return Number.isFinite(parsed) ? parsed : null; }
function gib(value: unknown): number | null { const parsed = numeric(value); return parsed == null ? null : parsed / (1024 ** 3); }
function counterSeries(rows: TelemetryHistoryPoint[], entityField: string, receiveField: string, sendField: string, receiveLabel: string, sendLabel: string): TelemetryChartSeries[] {
  const grouped = new Map<string, TelemetryHistoryPoint[]>();
  rows.forEach(point => { const entity = String(point[entityField] ?? 'неизвестно'); const entries = grouped.get(entity) ?? []; entries.push(point); grouped.set(entity, entries); });
  const series: TelemetryChartSeries[] = [];
  const palette = ['#54a6ff', '#e99858', '#7ac78f', '#b08be3', '#d2b553', '#56bdb1'];
  [...grouped.entries()].sort(([a], [b]) => a.localeCompare(b)).forEach(([entity, entries], index) => {
    for (const [field, label, shade] of [[receiveField, receiveLabel, 0], [sendField, sendLabel, 1]] as const) {
      let previous: number | null = null; let previousAt: number | null = null;
      const values = entries.map(point => {
        const time = new Date(point.sampled_at).getTime();
        const total = numeric(point[field]);
        const explicitDelta = numeric(point[`${field}_delta`]);
        const resets = numeric(point[`${field}_counter_resets`]) ?? 0;
        let rate: number | null = null;
        if (explicitDelta != null && resets === 0) {
          const bucket = numeric(point.bucket_seconds) ?? resolutionSeconds.value;
          rate = explicitDelta / bucket / (1024 ** 2);
        } else if (explicitDelta == null && total != null && previous != null && previousAt != null && total >= previous && time > previousAt) {
          rate = (total - previous) / ((time - previousAt) / 1000) / (1024 ** 2);
        }
        previous = total; previousAt = time;
        return [point.sampled_at, rate] as [string, number | null];
      });
      series.push({ name: `${entity} · ${label}`, color: palette[(index * 2 + shade) % palette.length], values });
    }
  });
  return series;
}
async function loadHistory(range = selectedRange.value, incremental = false) {
  historyLoading.value = true;
  selectedRange.value = range;
  try {
    const systemFrom = incremental ? nextTelemetryHistoryFrom(systemHistory.value, range.from) ?? range.from : range.from;
    const coreFrom = incremental ? nextTelemetryHistoryFrom(coreHistory.value, range.from) ?? range.from : range.from;
    const networkFrom = incremental ? nextTelemetryHistoryFrom(networkHistory.value, range.from) ?? range.from : range.from;
    const diskFrom = incremental ? nextTelemetryHistoryFrom(diskHistory.value, range.from) ?? range.from : range.from;
    const results = await Promise.all([
      api.telemetry.systemHistory(systemFrom.toISOString(), range.to.toISOString(), 1000),
      api.telemetry.cpuCoreHistory(coreFrom.toISOString(), range.to.toISOString(), 1000),
      api.telemetry.networkHistory(networkFrom.toISOString(), range.to.toISOString(), 2000),
      api.telemetry.diskHistory(diskFrom.toISOString(), range.to.toISOString(), 2000),
    ]);
    const systemRows = results[0].data.data ?? [];
    const coreRows = results[1].data.data ?? [];
    const networkRows = results[2].data.data ?? [];
    const diskRows = results[3].data.data ?? [];
    systemHistory.value = incremental ? mergeTelemetryHistoryRows(systemHistory.value, systemRows, range.from) : systemRows;
    coreHistory.value = incremental ? mergeTelemetryHistoryRows(coreHistory.value, coreRows, range.from, ['core_index']) : coreRows;
    networkHistory.value = incremental ? mergeTelemetryHistoryRows(networkHistory.value, networkRows, range.from, ['interface_name']) : networkRows;
    diskHistory.value = incremental ? mergeTelemetryHistoryRows(diskHistory.value, diskRows, range.from, ['device_name']) : diskRows;
    resolutionSeconds.value = results[0].data.meta?.resolution_seconds ?? 5;
    historyUpdatedAt.value = new Date(); historyError.value = '';
  } catch (error) { console.error('Ошибка исторической телеметрии системы:', error); historyError.value = 'Не удалось загрузить системную историю. Проверьте соединение и права доступа.'; }
  finally { historyLoading.value = false; void loadServiceTransitions(range); }
}
async function loadServiceTransitions(range: TelemetryPeriodRange): Promise<void> {
  const key = period.value === 'live' ? 'live' : `${range.from.toISOString()}|${range.to.toISOString()}`;
  const now = Date.now();
  if (key === lastTransitionRangeKey && now - lastTransitionRequestAt < 30_000) return;
  lastTransitionRangeKey = key;
  lastTransitionRequestAt = now;
  try {
    const response = await api.telemetry.serviceTransitions(range.from.toISOString(), range.to.toISOString(), 100);
    serviceTransitions.value = response.data.data ?? [];
    transitionError.value = false;
  } catch {
    serviceTransitions.value = [];
    transitionError.value = true;
  }
}
function applyHistoryRange(range: TelemetryPeriodRange) { selectedRange.value = range; void loadHistory(range); }
onMounted(() => { void refresh(); void loadHistory(); timer = setInterval(() => { void refresh(); if (period.value === 'live') void loadHistory(resolveTelemetryPeriod('live'), true); }, getMonitorRefreshMs()); });
onUnmounted(() => { if (timer) clearInterval(timer); });
</script>

<style scoped>
.system-history-heading { margin-top: 30px; }
.network-interface-card { margin-top: 14px; }
.system-event-hint { margin: 0 0 10px; color: var(--muted); font-size: 10px; }
.compact-heading { margin: 0 0 12px; }
.compact-heading h2 { margin: 0; }
.compact-heading p, .network-source-note, .network-empty { color: var(--muted); font-size: .9rem; margin: 5px 0 0; }
.network-interface-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 12px; }
.network-interface-item { border: 1px solid var(--line); border-radius: 12px; padding: 12px; min-width: 0; }
.network-interface-item h3 { margin: 0 0 8px; overflow-wrap: anywhere; }
.network-interface-item .info-row strong { text-align: right; }
.telemetry-chart-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
@media (max-width: 760px) { .telemetry-chart-grid { grid-template-columns: 1fr; } }
</style>
