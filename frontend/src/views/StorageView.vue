<template>
  <section class="page-view">
    <header class="page-heading">
      <div class="page-heading-copy">
        <p class="eyebrow">Инфраструктура / хранилище</p>
        <h1 class="page-title">Хранилище</h1>
      <p class="page-description">Файловые системы, каталоги, свободное место, inode и измеренная активность блочных устройств.</p>
      </div>
      <span class="updated-note">{{ sampledAt ? `Измерено ${formatDateTime(sampledAt)}` : 'Нет измерений' }}</span>
    </header>

    <div v-if="errorMessage" class="alert alert-error" role="alert"><TriangleAlert :size="17" />{{ errorMessage }}</div>
    <div class="alert alert-info storage-note"><HardDrive :size="17" /><span>Показываются только локальные блочные файловые системы и размеры двух заранее разрешённых каталогов, измеряемые не чаще раза в 12 часов с низким приоритетом. Произвольные пути не принимаются; сетевые файловые системы, псевдофайловые системы и временные точки монтирования исключены.</span></div>

    <div v-if="loading" class="surface loading-state"><div><div class="spinner" /><span>Загружаю сведения о файловых системах…</span></div></div>
    <template v-else>
      <div v-if="!filesystems.length" class="surface loading-state">Источник не вернул файловые системы. Отсутствие данных не заменяется нулевыми значениями.</div>
      <div v-else class="storage-grid">
        <article v-for="(filesystem, index) in filesystems" :key="filesystem.mount_point" class="info-card filesystem-card">
          <div class="filesystem-heading">
            <div><p class="eyebrow">{{ filesystem.filesystem_type || 'Файловая система' }}</p><h2>{{ filesystem.mount_point }}</h2></div>
            <span class="filesystem-color" :style="{ backgroundColor: colorFor(index) }" aria-hidden="true" />
          </div>
          <div class="info-list">
            <div class="info-row"><span>Устройство</span><strong class="device-name">{{ filesystem.device_name || 'Недоступно' }}</strong></div>
            <div class="info-row"><span>Пути монтирования</span><strong class="device-name">{{ (filesystem.mount_points?.length ? filesystem.mount_points : [filesystem.mount_point]).join(', ') }}</strong></div>
            <div class="info-row"><span>Занято</span><strong>{{ formatBytes(filesystem.used_bytes) }} / {{ formatBytes(filesystem.total_bytes) }}</strong></div>
            <div class="info-row"><span>Доступно пользователю</span><strong>{{ formatBytes(filesystem.available_bytes) }}</strong></div>
            <div class="info-row"><span>Зарезервировано FS</span><strong>{{ formatBytes(filesystem.reserved_bytes) }}</strong></div>
            <div class="info-row"><span>Использовано inode</span><strong>{{ inodeSummary(filesystem) }}</strong></div>
          </div>
          <div class="storage-meter" role="img" :aria-label="`Использовано ${percent(filesystem.usage_percent)}`">
            <span :style="{ width: `${clamp(filesystem.usage_percent)}%`, backgroundColor: colorFor(index) }" />
          </div>
          <div class="meter-label"><span>Занято</span><strong>{{ percent(filesystem.usage_percent) }}</strong></div>
        </article>
      </div>

      <div class="section-heading system-history-heading">
        <div><h2>История файловых систем</h2><p>Исторические значения из MariaDB · шаг {{ resolutionLabel }}</p></div>
        <span class="updated-note">{{ historyUpdatedAt ? `Обновлено ${formatTime(historyUpdatedAt)}` : 'История пока недоступна' }}</span>
      </div>
      <TelemetryPeriodControl v-model="period" :busy="historyLoading" storage-key="telemetry_storage_period" @apply="applyHistoryRange" />
      <TelemetryHistoryExport :range="selectedRange" />
      <p class="storage-history-note">Для длинных периодов используются только завершённые агрегированные временные интервалы; новые измерения отображаются сразу в коротких диапазонах.</p>
      <div v-if="historyError" class="alert alert-error" role="alert"><TriangleAlert :size="17" />{{ historyError }}</div>
      <div v-if="eventsUnavailable" class="alert alert-info" role="status">События для графиков сейчас недоступны; исторические показатели остаются доступными.</div>
      <div class="telemetry-chart-grid">
        <TelemetryLineChart title="Свободное место" subtitle="Доступно для записи по mount point; метки событий — только временной контекст" :series="availableSeries" :events="chartEvents" unit="ГиБ" :min="0" :expected-interval-seconds="resolutionSeconds" />
        <TelemetryLineChart title="Использование файловой системы" subtitle="Доля занятых блоков из statvfs; метки не указывают причинную связь" :series="usageSeries" :events="chartEvents" unit="%" :min="0" :max="100" :expected-interval-seconds="resolutionSeconds" />
        <TelemetryLineChart title="Занято inode" subtitle="Историческая доля inode при наличии исходных счётчиков" :series="inodeSeries" :events="chartEvents" unit="%" :min="0" :max="100" :expected-interval-seconds="resolutionSeconds" />
        <TelemetryLineChart title="Скорость чтения и записи" subtitle="/proc/diskstats; метки показывают события в выбранном времени" :series="throughputSeries" :events="chartEvents" unit="МиБ/с" :min="0" :expected-interval-seconds="resolutionSeconds" />
        <TelemetryLineChart title="IOPS" subtitle="Операции чтения/записи в секунду; метки дают временной контекст" :series="iopsSeries" :events="chartEvents" unit="операций/с" :min="0" :expected-interval-seconds="resolutionSeconds" />
        <TelemetryLineChart title="Средняя задержка I/O" subtitle="Средняя service time; метки не являются причинной атрибуцией" :series="latencySeries" :events="chartEvents" unit="мс/операцию" :min="0" :expected-interval-seconds="resolutionSeconds" />
        <TelemetryLineChart title="Время устройства с I/O" subtitle="Доля интервала с I/O; это занятость, не задержка" :series="ioBusySeries" :events="chartEvents" unit="% интервала" :expected-interval-seconds="resolutionSeconds" />
        <TelemetryLineChart title="Размер каталога моделей и системного журнала" subtitle="Низкоприоритетный обход только фиксированных каталогов; недоступные измерения остаются пропусками" :series="directorySizeSeries" unit="ГиБ" :min="0" :expected-interval-seconds="directorySizeIntervalSeconds" />
      </div>
      <p class="storage-history-note">Размеры резервных копий и Docker data не собираются: для них потребовались бы дополнительные права на пользовательский каталог и Docker storage. Размер MariaDB показывается отдельно в «База и хранение». SMART и температура накопителя не поддерживаются текущим read-only источником. Задержка I/O — средняя service time по Linux block counters, не percentile/SMART latency.</p>
      <div v-if="!historyLoading && !history.length" class="surface loading-state">За выбранный период нет сохранённых измерений файловых систем.</div>
    </template>
  </section>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { HardDrive, TriangleAlert } from 'lucide-vue-next';
import api from '@/api/api';
import { formatDateTime, formatTime } from '@/utils/timezone.mjs';
import type { FilesystemSnapshot, JournalEvent, TelemetryHistoryPoint } from '@/api/api';
import type { DirectorySizeSample } from '@/api/api';
import TelemetryLineChart, { type TelemetryChartSeries } from '@/components/TelemetryLineChart.vue';
import TelemetryPeriodControl from '@/components/TelemetryPeriodControl.vue';
import TelemetryHistoryExport from '@/components/TelemetryHistoryExport.vue';
import { getMonitorRefreshMs } from '@/utils/preferences';
import { resolveTelemetryPeriod, type TelemetryPeriodRange } from '@/utils/telemetryPeriod';
import { mergeTelemetryHistoryRows, nextTelemetryHistoryFrom } from '@/utils/incrementalTelemetryHistory.mjs';
import { blockIoRateSeries } from '@/utils/blockIoRates.mjs';
import { diskLatencySeries } from '@/utils/diskLatency.mjs';
import { selectTelemetryChartEvents } from '@/utils/telemetryChartEvents.mjs';

const palette = ['#596be3', '#24a278', '#e29b39', '#c6678b', '#5289bb', '#8d68cf', '#44a1a0', '#dc7856'];
const filesystems = ref<FilesystemSnapshot[]>([]);
const history = ref<TelemetryHistoryPoint[]>([]);
const diskHistory = ref<TelemetryHistoryPoint[]>([]);
const directorySizeHistory = ref<DirectorySizeSample[]>([]);
const journalEvents = ref<JournalEvent[]>([]);
const loading = ref(true);
const historyLoading = ref(false);
const errorMessage = ref('');
const historyError = ref('');
const eventsUnavailable = ref(false);
const sampledAt = ref<Date | null>(null);
const historyUpdatedAt = ref<Date | null>(null);
const period = ref(localStorage.getItem('telemetry_storage_period') || '1h');
const selectedRange = ref(resolveTelemetryPeriod(period.value));
const resolutionSeconds = ref(5);
const directorySizeIntervalSeconds = 43_200;
let timer: ReturnType<typeof setInterval> | undefined;
let lastEventRequestAt = 0;

const resolutionLabel = computed(() => resolutionSeconds.value < 60 ? '5 секунд' : resolutionSeconds.value < 3600 ? `${resolutionSeconds.value / 60} мин.` : `${resolutionSeconds.value / 3600} ч.`);
const availableSeries = computed(() => buildSeries('available_bytes', value => value == null ? null : value / (1024 ** 3)));
const usageSeries = computed(() => buildSeries('usage_percent', value => value));
const inodeSeries = computed(() => {
  const grouped = groupHistory();
  return [...grouped.entries()].sort(([a], [b]) => a.localeCompare(b)).map(([mount, rows], index) => ({
    name: mountLabel(mount, rows), color: colorFor(index), values: rows.map(point => {
      const total = numeric(point.inodes_total);
      const used = numeric(point.inodes_used);
      return [point.sampled_at, total && used != null ? used * 100 / total : null] as [string, number | null];
    }),
  }));
});
const throughputSeries = computed(() => blockIoRateSeries(diskHistory.value, [
  { field: 'read_bytes_total', label: 'Чтение', color: '#54a6ff', transform: (value: number) => value / (1024 ** 2) },
  { field: 'written_bytes_total', label: 'Запись', color: '#e99858', transform: (value: number) => value / (1024 ** 2) },
], resolutionSeconds.value));
const iopsSeries = computed(() => blockIoRateSeries(diskHistory.value, [
  { field: 'read_operations_total', label: 'Чтение', color: '#54a6ff', transform: (value: number) => value },
  { field: 'write_operations_total', label: 'Запись', color: '#e99858', transform: (value: number) => value },
], resolutionSeconds.value));
const ioBusySeries = computed(() => blockIoRateSeries(diskHistory.value, [
  { field: 'io_time_ms_total', label: 'Доля времени с I/O', color: '#b08be3', transform: (value: number) => value / 10 },
], resolutionSeconds.value));
const latencySeries = computed(() => diskLatencySeries(diskHistory.value, resolutionSeconds.value));
const directorySizeSeries = computed<TelemetryChartSeries[]>(() => [
  { name: 'Каталог моделей', color: '#596be3', values: directorySizeHistory.value.filter(row => row.scope === 'model_store').map(row => [row.sampled_at, finiteBytesToGiB(row.size_bytes)] as [string, number | null]) },
  { name: 'Системный журнал', color: '#e29b39', values: directorySizeHistory.value.filter(row => row.scope === 'system_journal').map(row => [row.sampled_at, finiteBytesToGiB(row.size_bytes)] as [string, number | null]) },
]);
const chartEvents = computed(() => selectTelemetryChartEvents(journalEvents.value, selectedRange.value.from, selectedRange.value.to, 8));

function numeric(value: unknown): number | null { if (typeof value !== 'number' && typeof value !== 'string') return null; const parsed = Number(value); return Number.isFinite(parsed) ? parsed : null; }
function finiteBytesToGiB(value: unknown): number | null { const bytes = numeric(value); return bytes == null || bytes < 0 ? null : bytes / (1024 ** 3); }
function colorFor(index: number): string { return palette[index % palette.length]; }
function clamp(value: unknown): number { return Math.max(0, Math.min(100, numeric(value) ?? 0)); }
function percent(value: unknown): string { const parsed = numeric(value); return parsed == null ? 'Недоступно' : `${parsed.toLocaleString('ru-RU', { maximumFractionDigits: 1 })}%`; }
function formatBytes(value: unknown): string {
  const bytes = numeric(value); if (bytes == null) return 'Недоступно'; if (bytes === 0) return '0 Б';
  const units = ['Б', 'КиБ', 'МиБ', 'ГиБ', 'ТиБ']; let amount = bytes; let index = 0;
  while (amount >= 1024 && index < units.length - 1) { amount /= 1024; index++; }
  return `${amount.toLocaleString('ru-RU', { maximumFractionDigits: index > 1 ? 1 : 0 })} ${units[index]}`;
}
function inodeSummary(filesystem: FilesystemSnapshot): string {
  const used = numeric(filesystem.inodes_used); const total = numeric(filesystem.inodes_total);
  if (used == null || total == null || total === 0) return 'Недоступно';
  return `${used.toLocaleString('ru-RU')} / ${total.toLocaleString('ru-RU')} (${(used * 100 / total).toLocaleString('ru-RU', { maximumFractionDigits: 1 })}%)`;
}
function groupHistory(): Map<string, TelemetryHistoryPoint[]> {
  const grouped = new Map<string, TelemetryHistoryPoint[]>();
  history.value.forEach(point => {
    const identity = [point.device_name ?? '', point.filesystem_type ?? '', point.total_bytes ?? '', point.inodes_total ?? ''].join('|');
    const rows = grouped.get(identity) ?? [];
    if (!rows.some(row => row.sampled_at === point.sampled_at)) rows.push(point);
    grouped.set(identity, rows);
  });
  return grouped;
}
function buildSeries(field: string, transform: (value: number | null) => number | null): TelemetryChartSeries[] {
  return [...groupHistory().entries()].sort(([a], [b]) => a.localeCompare(b)).map(([mount, rows], index) => ({
    name: mountLabel(mount, rows), color: colorFor(index), values: rows.map(point => [point.sampled_at, transform(numeric(point[field]))] as [string, number | null]),
  }));
}
function mountLabel(identity: string, rows: TelemetryHistoryPoint[]): string {
  const sample = rows[0];
  const current = filesystems.value.find(item => [item.device_name ?? '', item.filesystem_type ?? '', item.total_bytes ?? '', item.inodes_total ?? ''].join('|') === identity);
  const primary = current?.mount_point || String(sample?.mount_point ?? 'неизвестно');
  const aliases = current?.mount_points?.length ?? 0;
  return aliases > 1 ? `${primary} · +${aliases - 1}` : primary;
}
async function refresh() {
  try {
    const response = await api.telemetry.filesystemsLatest();
    filesystems.value = response.data.data ?? [];
    sampledAt.value = response.data.meta?.sampled_at ? new Date(response.data.meta.sampled_at) : null;
    errorMessage.value = '';
  } catch (error) { console.error('Ошибка инвентаризации файловых систем:', error); errorMessage.value = 'Не удалось получить инвентаризацию файловых систем.'; }
  finally { loading.value = false; }
}
async function loadHistory(range = selectedRange.value, refreshEvents = true, incremental = false) {
  historyLoading.value = true;
  selectedRange.value = range;
  if (refreshEvents) { journalEvents.value = []; eventsUnavailable.value = false; }
  try {
    const filesystemFrom = incremental ? nextTelemetryHistoryFrom(history.value, range.from) ?? range.from : range.from;
    const diskFrom = incremental ? nextTelemetryHistoryFrom(diskHistory.value, range.from) ?? range.from : range.from;
    const directoryFrom = incremental ? nextTelemetryHistoryFrom(directorySizeHistory.value, range.from) ?? range.from : range.from;
    const [result, disks, directorySizes] = await Promise.all([
      api.telemetry.filesystemsHistory(filesystemFrom.toISOString(), range.to.toISOString(), 2000),
      api.telemetry.diskHistory(diskFrom.toISOString(), range.to.toISOString(), 2000),
      api.telemetry.directorySizesHistory(directoryFrom.toISOString(), range.to.toISOString(), 20000),
    ]);
    const filesystemRows = result.data.data ?? [];
    const diskRows = disks.data.data ?? [];
    const directoryRows = directorySizes.data.data ?? [];
    history.value = incremental ? mergeTelemetryHistoryRows(history.value, filesystemRows, range.from, ['mount_point']) : filesystemRows;
    diskHistory.value = incremental ? mergeTelemetryHistoryRows(diskHistory.value, diskRows, range.from, ['device_name']) : diskRows;
    directorySizeHistory.value = incremental ? mergeTelemetryHistoryRows(directorySizeHistory.value, directoryRows, range.from, ['scope']) : directoryRows;
    resolutionSeconds.value = result.data.meta?.resolution_seconds ?? disks.data.meta?.resolution_seconds ?? 5;
    historyUpdatedAt.value = new Date(); historyError.value = '';
    if (refreshEvents) {
      lastEventRequestAt = Date.now();
      try {
        const eventResponse = await api.telemetry.journalEvents({ from: range.from.toISOString(), to: range.to.toISOString(), limit: 8 });
        journalEvents.value = eventResponse.data.data ?? [];
        eventsUnavailable.value = false;
      } catch { journalEvents.value = []; eventsUnavailable.value = true; }
    }
  } catch (error) { console.error('Ошибка истории файловых систем:', error); historyError.value = 'Не удалось загрузить историю файловых систем.'; }
  finally { historyLoading.value = false; }
}
function applyHistoryRange(range: TelemetryPeriodRange) { selectedRange.value = range; void loadHistory(range); }
onMounted(() => { void refresh(); void loadHistory(); timer = setInterval(() => { void refresh(); if (period.value === 'live') void loadHistory(resolveTelemetryPeriod('live'), Date.now() - lastEventRequestAt >= 30_000, true); }, getMonitorRefreshMs()); });
onUnmounted(() => { if (timer) clearInterval(timer); });
</script>

<style scoped>
.storage-note { align-items: flex-start; margin-bottom: 16px; }
.storage-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 340px), 1fr)); gap: 14px; }
.filesystem-card { min-width: 0; }
.filesystem-heading { display: flex; justify-content: space-between; align-items: start; gap: 12px; margin-bottom: 14px; }
.filesystem-heading .eyebrow { margin: 0 0 5px; }
.filesystem-heading h2 { margin: 0; font-size: 19px; overflow-wrap: anywhere; }
.filesystem-color { width: 10px; height: 10px; border-radius: 50%; flex: 0 0 auto; margin-top: 6px; }
.device-name { overflow-wrap: anywhere; text-align: right; }
.storage-meter { height: 8px; margin-top: 18px; border-radius: 999px; overflow: hidden; background: var(--surface-muted, #edf0f5); }
.storage-meter span { display: block; height: 100%; border-radius: inherit; }
.meter-label { display: flex; justify-content: space-between; gap: 8px; margin-top: 7px; color: var(--muted, #748096); font-size: 12px; }
.meter-label strong { color: var(--ink, #172033); }
.system-history-heading { margin-top: 30px; }
.storage-history-note { margin: 8px 2px 14px; color: var(--muted, #748096); font-size: 12px; }
.telemetry-chart-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
@media (max-width: 760px) { .telemetry-chart-grid { grid-template-columns: 1fr; } }
</style>
