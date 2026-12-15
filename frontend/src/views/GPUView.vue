<template>
  <section class="page-view">
    <header class="page-heading">
      <div class="page-heading-copy">
        <p class="eyebrow">Аппаратное обеспечение</p>
        <h1 class="page-title">Видеокарты</h1>
        <p class="page-description">Память, температура, загрузка и PCIe-состояние всех обнаруженных GPU.</p>
      </div>
      <div class="page-actions">
        <span class="updated-note">{{ updatedAt ? `Обновлено ${formatTime(updatedAt)}` : '' }}</span>
        <button class="button button-secondary" :disabled="refreshing" @click="refresh">
          <RefreshCw :size="15" :class="{ spinning: refreshing }" /> Обновить
        </button>
      </div>
    </header>

    <div v-if="errorMessage" class="alert alert-error" role="alert"><TriangleAlert :size="17" />{{ errorMessage }}</div>
    <div class="alert alert-info gpu-availability-note" role="note">«—» означает, что Host Agent или драйвер не передал это измерение. Датчик может быть недоступен или не поддерживаться данной картой/драйвером; значение не рассчитывается и не подменяется.</div>
    <div v-if="loading || !filtersReady" class="surface loading-state"><div><div class="spinner" /><span>{{ filtersReady ? 'Получаю данные видеокарт…' : 'Восстанавливаю настройки GPU…' }}</span></div></div>
    <template v-else-if="gpus.length">
      <div class="gpu-toolbar surface">
        <label class="gpu-search"><span>Поиск GPU</span><input v-model="search" type="search" maxlength="100" placeholder="Название, UUID или PCI BDF" /></label>
        <label class="gpu-filter"><span>Фильтр</span><select v-model="activityFilter"><option value="all">Все карты</option><option value="active">Есть загрузка</option><option value="idle">Простой</option></select></label>
        <label class="gpu-sort"><span>Сортировка</span><select v-model="sortBy"><option value="index">По индексу</option><option value="utilization">По загрузке</option><option value="temperature">По температуре</option><option value="memory">По VRAM</option><option value="power">По мощности</option></select></label>
        <button type="button" class="button button-secondary gpu-compare-action" :disabled="selectedGpus.length < 2" @click="compareOpen = !compareOpen">
          {{ compareOpen ? 'Скрыть сравнение' : `Сравнить (${selectedGpus.length})` }}
        </button>
        <div class="gpu-view-toggle" role="group" aria-label="Вид списка видеокарт">
          <button type="button" :aria-pressed="viewMode === 'cards'" :class="{ selected: viewMode === 'cards' }" @click="viewMode = 'cards'">Карточки</button>
          <button type="button" :aria-pressed="viewMode === 'table'" :class="{ selected: viewMode === 'table' }" @click="viewMode = 'table'">Таблица</button>
        </div>
        <TableColumnChooser v-if="viewMode === 'table'" v-model="visibleTableColumns" table="gpus" :columns="tableColumns" />
        <button type="button" class="button button-secondary gpu-filter-reset" @click="resetGpuFilters">Сбросить фильтры</button>
        <p v-if="gpuFilterPreferenceNotice" class="gpu-filter-preference" role="status">{{ gpuFilterPreferenceNotice }}</p>
      </div>
      <div class="gpu-history-controls surface">
        <div><strong>Исторический период</strong><small>Период общий для тепловой карты и графиков сравнения</small></div>
        <TelemetryPeriodControl v-model="heatmapPeriod" :busy="heatmapLoading || comparisonHistoryLoading" storage-key="gpu_heatmap_period" @apply="applyHeatmapPeriod" />
      </div>
      <section v-if="compareOpen" class="surface gpu-comparison" aria-labelledby="gpu-comparison-title">
        <div class="comparison-heading">
          <div>
            <p class="eyebrow">Текущее состояние</p>
            <h2 id="gpu-comparison-title">Сравнение видеокарт</h2>
            <p>Таблица показывает последние измерения; графики ниже сравнивают выбранные GPU за общий исторический период. Одновременно можно выбрать до четырёх карт.</p>
          </div>
          <button type="button" class="button button-secondary" @click="compareOpen = false">Закрыть</button>
        </div>
        <div class="comparison-scroll">
          <table class="gpu-compare-table">
            <thead><tr><th>Показатель</th><th v-for="gpu in selectedGpus" :key="gpu.gpu_uuid">GPU {{ gpu.gpu_index }} · {{ displayGpuName(gpu) }}<small>{{ gpu.pci_bus_id || gpu.gpu_uuid }}</small></th></tr></thead>
            <tbody><tr v-for="metric in comparisonMetrics" :key="metric.key"><th scope="row">{{ metric.label }}</th><td v-for="gpu in selectedGpus" :key="gpu.gpu_uuid">{{ metric.value(gpu) }}</td></tr></tbody>
          </table>
        </div>
        <div class="comparison-history-heading"><div><h3>Историческая динамика выбранных GPU</h3><p>{{ comparisonHistorySummary }}</p></div></div>
        <div v-if="comparisonHistoryError" class="alert alert-error" role="alert"><TriangleAlert :size="16" />{{ comparisonHistoryError }}</div>
        <div v-if="comparisonHistoryLoading && !Object.keys(comparisonHistory).length" class="heatmap-empty">Загружаю отдельную историю для каждой выбранной карты…</div>
        <div v-else-if="selectedGpus.length < 2" class="heatmap-empty">Выберите не менее двух GPU.</div>
        <div v-else-if="!hasComparisonMeasurements" class="heatmap-empty">Нет измерений выбранных показателей GPU для этого периода.</div>
        <div v-else class="telemetry-chart-grid gpu-comparison-charts">
          <TelemetryLineChart title="Загрузка GPU" subtitle="Линии разделены по стабильному UUID карты" :series="comparisonHistorySeries('gpu_utilization_percent')" unit="%" :min="0" :max="100" :expected-interval-seconds="comparisonResolutionSeconds" />
          <TelemetryLineChart title="Температура GPU" subtitle="Только значения, реально доступные драйверу" :series="comparisonHistorySeries('temperature_c')" unit="°C" :min="0" :expected-interval-seconds="comparisonResolutionSeconds" />
          <TelemetryLineChart title="Занятая VRAM" subtitle="Показания каждой выбранной карты отдельно" :series="comparisonHistorySeries('memory_used_bytes', 1024 ** 3)" unit="ГиБ" :min="0" :expected-interval-seconds="comparisonResolutionSeconds" />
          <TelemetryLineChart title="Мощность GPU" subtitle="Не является потреблением сервера из розетки" :series="comparisonHistorySeries('power_usage_watts')" unit="Вт" :min="0" :expected-interval-seconds="comparisonResolutionSeconds" />
          <TelemetryLineChart v-if="hasComparisonMetric('pcie_generation_current')" title="Поколение PCIe" subtitle="Наблюдаемая скорость link; пропускная способность из неё не выводится" :series="comparisonHistorySeries('pcie_generation_current')" unit="Gen" :min="0" :expected-interval-seconds="comparisonResolutionSeconds" />
          <TelemetryLineChart v-if="hasComparisonMetric('pcie_width_current')" title="Ширина PCIe link" subtitle="Число реально согласованных линий, если сообщает драйвер" :series="comparisonHistorySeries('pcie_width_current')" unit="линий" :min="0" :expected-interval-seconds="comparisonResolutionSeconds" />
        </div>
      </section>
      <section class="surface gpu-heatmap" aria-labelledby="gpu-heatmap-title">
        <div class="heatmap-heading">
          <div>
            <p class="eyebrow">Историческое сравнение</p>
            <h2 id="gpu-heatmap-title">Тепловая карта видеокарт</h2>
            <p>Среднее по реальным измерениям в каждом временном интервале. Пустая ячейка означает отсутствие данных.</p>
          </div>
          <label class="heatmap-metric">Показатель
            <select v-model="heatmapMetric">
              <option value="utilization">Загрузка GPU</option>
              <option value="temperature">Температура</option>
              <option value="memory">Занятая VRAM</option>
            </select>
          </label>
        </div>
        <div v-if="heatmapError" class="alert alert-error" role="alert"><TriangleAlert :size="16" />{{ heatmapError }}</div>
        <div v-if="heatmapLoading && !heatmapRows.length" class="heatmap-empty">Загружаю сохранённые измерения…</div>
        <template v-else-if="heatmapRows.length">
          <p class="heatmap-meta">
            {{ heatmapMeta?.aggregation === 'rollup' ? `Агрегированные данные · шаг ${heatmapMeta.resolution_seconds ?? '—'} с` : 'Исходные измерения' }}
            · {{ heatmapMeta?.count ?? 0 }} точек
            <strong v-if="heatmapMeta?.truncated">· выборка ограничена сервером</strong>
          </p>
          <div class="heatmap-scroll">
            <div class="heatmap-axis"><span>GPU / BDF</span><div class="heatmap-ticks"><span v-for="tick in heatmapTicks" :key="tick.key">{{ tick.label }}</span></div></div>
            <div v-for="row in heatmapRows" :key="row.gpu.gpu_uuid" class="heatmap-row">
              <RouterLink class="heatmap-gpu-label" :to="`/gpu/${encodeURIComponent(row.gpu.gpu_uuid)}`" :title="`${row.gpu.gpu_name} · ${row.gpu.gpu_uuid}`">
                <strong>GPU {{ row.gpu.gpu_index ?? '—' }}</strong><small>{{ displayGpuName(row.gpu) }} · {{ row.gpu.pci_bus_id || row.gpu.gpu_uuid }}</small>
              </RouterLink>
              <div class="heatmap-cells">
                <span v-for="(cell, index) in row.cells" :key="index" class="heatmap-cell" :class="{ 'heatmap-no-data': cell.value === null }" :style="cellStyle(cell.value)" :title="cellTitle(row.gpu, cell)" :aria-label="cellTitle(row.gpu, cell)" role="img" />
              </div>
            </div>
          </div>
          <div class="heatmap-legend"><span>Ниже</span><div class="heatmap-gradient" /><span>Выше</span><small>{{ heatmapScaleLabel }}</small></div>
          <p class="heatmap-footnote">{{ heatmapUpdatedAt ? `История загружена ${formatTime(heatmapUpdatedAt)}.` : '' }} Значения не интерполируются через пропуски.</p>
        </template>
        <div v-else class="heatmap-empty">За выбранный период сохранённых измерений нет.</div>
      </section>
      <div v-if="viewMode === 'table'" class="gpu-table-wrap surface">
        <p class="gpu-table-scroll-hint">Таблицу можно прокручивать по горизонтали.</p>
        <table class="gpu-table">
          <thead><tr><th><span class="sr-only">Выбор</span></th><th v-if="hasTableColumn('name')">GPU</th><th v-if="hasTableColumn('uuid')">UUID</th><th v-if="hasTableColumn('pci')">PCI BDF</th><th v-if="hasTableColumn('utilization')">Загрузка</th><th v-if="hasTableColumn('vram')">VRAM</th><th v-if="hasTableColumn('temperature')">Температура</th><th v-if="hasTableColumn('power')">Мощность</th><th v-if="hasTableColumn('pstate')">P-State</th><th v-if="hasTableColumn('pcie')">PCIe</th><th></th></tr></thead>
          <tbody>
            <tr v-for="gpu in visibleGpus" :key="gpu.gpu_uuid || gpu.gpu_index">
              <td><input v-if="gpu.gpu_uuid" v-model="selectedGpuUuids" type="checkbox" :value="gpu.gpu_uuid" :disabled="selectedGpuUuids.length >= 4 && !selectedGpuUuids.includes(gpu.gpu_uuid)" :aria-label="`Выбрать GPU ${gpu.gpu_index} для сравнения`" /></td>
              <td v-if="hasTableColumn('name')"><strong>GPU {{ gpu.gpu_index }} · {{ displayGpuName(gpu) }}</strong><input v-if="gpu.gpu_uuid" v-model="gpuLabelDrafts[gpu.gpu_uuid]" class="gpu-label-input" maxlength="64" :aria-label="`Пользовательское имя GPU ${gpu.gpu_index}`" placeholder="Задать имя карты" @change="saveGpuLabel(gpu.gpu_uuid)" /><small v-if="gpu.gpu_uuid && labelSaveState[gpu.gpu_uuid]">{{ labelSaveState[gpu.gpu_uuid] }}</small></td>
              <td v-if="hasTableColumn('uuid')" class="mono" :title="gpu.gpu_uuid">{{ shortUuid(gpu.gpu_uuid) }}</td>
              <td v-if="hasTableColumn('pci')" class="mono">{{ gpu.pci_bus_id || '—' }}</td>
              <td v-if="hasTableColumn('utilization')">{{ display(gpu.gpu_utilization, '%') }}</td>
              <td v-if="hasTableColumn('vram')">{{ formatMemory(gpu.memory_used) }} / {{ formatMemory(gpu.memory_total) }}</td>
              <td v-if="hasTableColumn('temperature')"><span :class="temperatureClass(gpu.temperature)">{{ display(gpu.temperature, ' °C') }}</span></td>
              <td v-if="hasTableColumn('power')">{{ display(gpu.power_usage, ' Вт') }}</td>
              <td v-if="hasTableColumn('pstate')">{{ gpu.pstate || '—' }}</td>
              <td v-if="hasTableColumn('pcie')">{{ gpu.pcie_link || '—' }}</td>
              <td><RouterLink v-if="gpu.gpu_uuid" :to="`/gpu/${encodeURIComponent(gpu.gpu_uuid)}`" class="text-link">История →</RouterLink></td>
            </tr>
          </tbody>
        </table>
        <div v-if="!visibleGpus.length" class="empty-table">По заданным условиям видеокарты не найдены.</div>
      </div>
      <div v-else class="gpu-grid">
      <article v-for="gpu in visibleGpus" :key="gpu.gpu_uuid || gpu.gpu_index" class="gpu-card">
        <header class="gpu-card-header">
          <div>
            <label class="gpu-compare-select"><input v-if="gpu.gpu_uuid" v-model="selectedGpuUuids" type="checkbox" :value="gpu.gpu_uuid" :disabled="selectedGpuUuids.length >= 4 && !selectedGpuUuids.includes(gpu.gpu_uuid)" :aria-label="`Выбрать GPU ${gpu.gpu_index} для сравнения`" /><span>Сравнить</span></label>
            <h2>{{ displayGpuName(gpu) }}</h2>
            <p class="gpu-card-subtitle">GPU {{ gpu.gpu_index }} · {{ gpu.pci_bus_id || 'PCIe не указан' }}</p>
            <input v-if="gpu.gpu_uuid" v-model="gpuLabelDrafts[gpu.gpu_uuid]" class="gpu-label-input" maxlength="64" :aria-label="`Пользовательское имя GPU ${gpu.gpu_index}`" placeholder="Например: верхний ряд — карта 1" @change="saveGpuLabel(gpu.gpu_uuid)" />
            <small v-if="gpu.gpu_uuid && labelSaveState[gpu.gpu_uuid]" class="gpu-label-status">{{ labelSaveState[gpu.gpu_uuid] }}</small>
          </div>
          <span class="gpu-temperature" :class="temperatureClass(gpu.temperature)">{{ gpu.temperature == null ? '—' : `${gpu.temperature} °C` }}</span>
        </header>

        <div class="gpu-usage-row"><span>Загрузка графического процессора</span><strong>{{ display(gpu.gpu_utilization, '%') }}</strong></div>
        <div class="progress-track"><div class="progress-bar" :style="{ width: `${clampPercent(gpu.gpu_utilization)}%` }" /></div>

        <div class="gpu-stats">
          <div class="gpu-stat"><span class="gpu-stat-label">Видеопамять</span><span class="gpu-stat-value">{{ formatMemory(gpu.memory_used) }} / {{ formatMemory(gpu.memory_total) }}</span></div>
          <div class="gpu-stat"><span class="gpu-stat-label">Свободно</span><span class="gpu-stat-value">{{ formatMemory(gpu.memory_free) }}</span></div>
          <div class="gpu-stat"><span class="gpu-stat-label">Мощность</span><span class="gpu-stat-value">{{ display(gpu.power_usage, ' Вт') }} / {{ display(gpu.power_limit, ' Вт') }}</span></div>
          <div class="gpu-stat"><span class="gpu-stat-label">PCIe</span><span class="gpu-stat-value">{{ gpu.pcie_link || 'Скорость не запрошена' }}</span></div>
          <div class="gpu-stat"><span class="gpu-stat-label">P-State</span><span class="gpu-stat-value">{{ gpu.pstate || '—' }}</span></div>
          <div class="gpu-stat"><span class="gpu-stat-label">Вентилятор</span><span class="gpu-stat-value">{{ display(gpu.fan_speed, '%') }}</span></div>
          <div class="gpu-stat"><span class="gpu-stat-label">Вычислительная архитектура</span><span class="gpu-stat-value">{{ gpu.compute_capability || '—' }}</span></div>
          <div class="gpu-stat"><span class="gpu-stat-label">Версия драйвера</span><span class="gpu-stat-value">{{ gpu.driver_version || '—' }}</span></div>
          <div class="gpu-stat"><span class="gpu-stat-label">UUID</span><span class="gpu-stat-value mono" :title="gpu.gpu_uuid">{{ shortUuid(gpu.gpu_uuid) }}</span></div>
        </div>
        <RouterLink v-if="gpu.gpu_uuid" class="gpu-history-link" :to="`/gpu/${encodeURIComponent(gpu.gpu_uuid)}`">История и аналитика <span aria-hidden="true">→</span></RouterLink>
      </article>
      </div>
    </template>
    <div v-else class="surface loading-state">Сервер не вернул данные видеокарт.</div>
  </section>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch, nextTick } from 'vue';
import { RouterLink } from 'vue-router';
import { RefreshCw, TriangleAlert } from 'lucide-vue-next';
import api from '@/api/api';
import { formatDateTime, formatTime } from '@/utils/timezone.mjs';
import type { GpuMetric, GpuViewFilters, TelemetryHistoryPoint, TelemetryEnvelope } from '@/api/api';
import TelemetryPeriodControl from '@/components/TelemetryPeriodControl.vue';
import TelemetryLineChart, { type TelemetryChartSeries } from '@/components/TelemetryLineChart.vue';
import TableColumnChooser from '@/components/TableColumnChooser.vue';
import { getMonitorRefreshMs } from '@/utils/preferences';
import { resolveTelemetryPeriod, type TelemetryPeriodRange } from '@/utils/telemetryPeriod';
import { buildGpuComparisonSeries } from '@/utils/gpuComparison.mjs';
import { defaultGpuFilters, normalizeGpuFilters, readGpuFilters, writeGpuFilters } from '@/utils/gpuFilters.mjs';
import { mergeTelemetryHistoryRows, nextTelemetryHistoryFrom } from '@/utils/incrementalTelemetryHistory.mjs';

const loading = ref(true);
const filtersReady = ref(false);
const gpuFilterPreferenceNotice = ref('');
const refreshing = ref(false);
const gpus = ref<GpuMetric[]>([]);
const gpuLabels = ref<Record<string, string>>({});
const gpuLabelDrafts = ref<Record<string, string>>({});
const labelSaveState = ref<Record<string, string>>({});
const errorMessage = ref('');
const updatedAt = ref<Date | null>(null);
const search = ref('');
const activityFilter = ref<'all' | 'active' | 'idle'>('all');
const sortBy = ref<'index' | 'utilization' | 'temperature' | 'memory' | 'power'>('index');
const viewMode = ref<'cards' | 'table'>('cards');
const tableColumns = [
  { id: 'name', label: 'GPU' }, { id: 'uuid', label: 'UUID' }, { id: 'pci', label: 'PCI BDF' },
  { id: 'utilization', label: 'Загрузка' }, { id: 'vram', label: 'VRAM' }, { id: 'temperature', label: 'Температура' },
  { id: 'power', label: 'Мощность' }, { id: 'pstate', label: 'P-State' }, { id: 'pcie', label: 'PCIe' },
];
const visibleTableColumns = ref(tableColumns.map((column) => column.id));
const hasTableColumn = (id: string) => visibleTableColumns.value.includes(id);
const selectedGpuUuids = ref<string[]>([]);
const compareOpen = ref(false);
const heatmapMetric = ref<'utilization' | 'temperature' | 'memory'>('utilization');
const heatmapPeriod = ref(localStorage.getItem('gpu_heatmap_period') || '1h');
const heatmapRange = ref(resolveTelemetryPeriod(heatmapPeriod.value));
const heatmapPoints = ref<TelemetryHistoryPoint[]>([]);
const heatmapMeta = ref<TelemetryEnvelope<TelemetryHistoryPoint[]>['meta'] | null>(null);
const heatmapLoading = ref(false);
const heatmapError = ref('');
const heatmapUpdatedAt = ref<Date | null>(null);
let heatmapRequest = 0;
let heatmapLoadedPeriod: string | null = null;
const comparisonHistory = ref<Record<string, { points: TelemetryHistoryPoint[]; resolutionSeconds: number; aggregation: 'raw' | 'rollup' }>>({});
const comparisonHistoryLoading = ref(false);
const comparisonHistoryError = ref('');
let comparisonHistoryRequest = 0;
let timer: ReturnType<typeof setInterval> | undefined;
let filterSaveTimer: ReturnType<typeof setTimeout> | undefined;
let filterStorageKey = '';
let restoringFilters = false;
let pageActive = true;
let filterSaveRevision = 0;
let filterSaveQueue: Promise<void> = Promise.resolve();

function gpuFilterSnapshot(): GpuViewFilters {
  return normalizeGpuFilters({
    search: search.value, activity: activityFilter.value, sort: sortBy.value, view: viewMode.value,
    selected_uuids: selectedGpuUuids.value, compare_open: compareOpen.value,
    heatmap_metric: heatmapMetric.value, heatmap_period: heatmapPeriod.value,
  });
}

function applyGpuFilters(value: unknown): void {
  const filters = normalizeGpuFilters(value);
  search.value = filters.search;
  activityFilter.value = filters.activity;
  sortBy.value = filters.sort;
  viewMode.value = filters.view;
  selectedGpuUuids.value = filters.selected_uuids;
  compareOpen.value = filters.compare_open;
  heatmapMetric.value = filters.heatmap_metric;
  heatmapPeriod.value = filters.heatmap_period;
  const storedFrom = localStorage.getItem('telemetry_global_from');
  const storedTo = localStorage.getItem('telemetry_global_to');
  const customRange = filters.heatmap_period === 'custom' && storedFrom && storedTo
    ? { from: new Date(storedFrom), to: new Date(storedTo), period: 'custom' }
    : null;
  heatmapRange.value = customRange && Number.isFinite(customRange.from.getTime()) && Number.isFinite(customRange.to.getTime())
    && customRange.from < customRange.to ? customRange : resolveTelemetryPeriod(filters.heatmap_period);
}

async function loadGpuFilterPreferences(): Promise<void> {
  restoringFilters = true;
  let localFallback: GpuViewFilters | null = null;
  try {
    const profile = await api.auth.me();
    filterStorageKey = `ai-control-center:gpu-filters:v1:user:${profile.data.id}`;
    localFallback = readGpuFilters(localStorage, filterStorageKey);
    try {
      const response = await api.gpuFilterPreferences.get();
      const filters = normalizeGpuFilters(response.data.data);
      applyGpuFilters(filters);
      writeGpuFilters(localStorage, filterStorageKey, filters);
      gpuFilterPreferenceNotice.value = '';
    } catch (error) {
      applyGpuFilters(localFallback ?? defaultGpuFilters);
      gpuFilterPreferenceNotice.value = localFallback
        ? 'Серверные настройки временно недоступны; восстановлена локальная копия для этой учётной записи.'
        : 'Не удалось восстановить настройки с сервера; применены значения по умолчанию.';
      console.warn('Не удалось восстановить фильтры GPU:', error);
    }
  } catch (error) {
    applyGpuFilters(defaultGpuFilters);
    gpuFilterPreferenceNotice.value = 'Не удалось определить учётную запись; настройки фильтров не восстановлены.';
    console.warn('Не удалось определить пользователя для настроек GPU:', error);
  }
  await nextTick();
  restoringFilters = false;
  filtersReady.value = true;
}

function saveGpuFilterPreferences(): void {
  if (!filtersReady.value || !filterStorageKey) return;
  const filters = gpuFilterSnapshot();
  writeGpuFilters(localStorage, filterStorageKey, filters);
  const token = localStorage.getItem('auth_token');
  const storageKey = filterStorageKey;
  const revision = ++filterSaveRevision;
  gpuFilterPreferenceNotice.value = 'Сохраняю настройки…';
  filterSaveQueue = filterSaveQueue.then(async () => {
    if (revision !== filterSaveRevision || storageKey !== filterStorageKey || token !== localStorage.getItem('auth_token')) return;
    try {
      const response = await api.gpuFilterPreferences.save(filters);
      if (revision !== filterSaveRevision || storageKey !== filterStorageKey || token !== localStorage.getItem('auth_token')) return;
      writeGpuFilters(localStorage, storageKey, normalizeGpuFilters(response.data.data));
      gpuFilterPreferenceNotice.value = 'Настройки фильтров сохранены в профиле.';
    } catch (error) {
      if (revision !== filterSaveRevision || storageKey !== filterStorageKey || token !== localStorage.getItem('auth_token')) return;
      gpuFilterPreferenceNotice.value = 'Сервер не сохранил настройки; локальная копия для этой учётной записи сохранена.';
      console.warn('Не удалось сохранить фильтры GPU:', error);
    }
  });
}

function scheduleGpuFilterSave(): void {
  if (!filtersReady.value || restoringFilters) return;
  if (filterSaveTimer) clearTimeout(filterSaveTimer);
  filterSaveTimer = setTimeout(() => {
    filterSaveTimer = undefined;
    void saveGpuFilterPreferences();
  }, 400);
}

function resetGpuFilters(): void {
  restoringFilters = true;
  applyGpuFilters(defaultGpuFilters);
  void nextTick(() => {
    restoringFilters = false;
    scheduleGpuFilterSave();
  });
}

watch([search, activityFilter, sortBy, viewMode, selectedGpuUuids, compareOpen, heatmapMetric, heatmapPeriod], scheduleGpuFilterSave, { deep: true });

interface HeatmapCell { value: number | null; samples: number; from: number; to: number }
const heatmapTicks = computed(() => Array.from({ length: 5 }, (_, index) => {
  const at = heatmapRange.value.from.getTime() + (heatmapRange.value.to.getTime() - heatmapRange.value.from.getTime()) * index / 4;
  return { key: index, label: formatTime(new Date(at), { hour: '2-digit', minute: '2-digit', ...(heatmapRange.value.period === 'live' || heatmapRange.value.period.endsWith('h') ? {} : { day: '2-digit', month: '2-digit' }) }) };
}));
const heatmapScaleLabel = computed(() => heatmapMetric.value === 'temperature' ? 'температура, °C' : heatmapMetric.value === 'memory' ? 'VRAM, %' : 'загрузка GPU, %');
const heatmapRows = computed(() => {
  const span = Math.max(1, heatmapRange.value.to.getTime() - heatmapRange.value.from.getTime());
  return gpus.value.filter((gpu) => Boolean(gpu.gpu_uuid)).map((gpu) => {
    const buckets = Array.from({ length: 24 }, (_, index) => ({ total: 0, samples: 0, from: heatmapRange.value.from.getTime() + span * index / 24, to: heatmapRange.value.from.getTime() + span * (index + 1) / 24 }));
    for (const point of heatmapPoints.value) {
      if (point.gpu_uuid !== gpu.gpu_uuid) continue;
      const timestamp = new Date(point.sampled_at).getTime();
      if (!Number.isFinite(timestamp) || timestamp < heatmapRange.value.from.getTime() || timestamp > heatmapRange.value.to.getTime()) continue;
      const index = Math.min(23, Math.floor((timestamp - heatmapRange.value.from.getTime()) / span * 24));
      const value = heatmapValue(point, gpu);
      if (value === null) continue;
      const weight = Math.max(1, Number(point.sample_count) || 1);
      buckets[index].total += value * weight;
      buckets[index].samples += weight;
    }
    return { gpu, cells: buckets.map((bucket): HeatmapCell => ({ value: bucket.samples ? bucket.total / bucket.samples : null, samples: bucket.samples, from: bucket.from, to: bucket.to })) };
  });
});

function heatmapValue(point: TelemetryHistoryPoint, gpu: GpuMetric): number | null {
  if (heatmapMetric.value === 'utilization') return finiteNumber(point.gpu_utilization_percent);
  if (heatmapMetric.value === 'temperature') return finiteNumber(point.temperature_c);
  const used = finiteNumber(point.memory_used_bytes);
  const total = finiteNumber(gpu.memory_total);
  return used === null || total === null || total <= 0 ? null : used / (total * 1024 * 1024) * 100;
}
function finiteNumber(value: string | number | null | undefined): number | null {
  if (value === null || value === undefined || value === '') return null;
  const number = Number(value);
  return Number.isFinite(number) ? number : null;
}
function cellStyle(value: number | null): Record<string, string> {
  if (value === null) return {};
  const normalized = heatmapMetric.value === 'temperature' ? clampPercent((value - 25) / 60 * 100) : clampPercent(value);
  return { backgroundColor: `hsl(${120 - normalized * 1.2} 68% 46%)` };
}
function cellTitle(gpu: GpuMetric, cell: HeatmapCell): string {
  const interval = `${formatDateTime(new Date(cell.from))} — ${formatDateTime(new Date(cell.to))}`;
  if (cell.value === null) return `GPU ${gpu.gpu_index}: нет измерений · ${interval}`;
  const value = heatmapMetric.value === 'temperature' ? `${cell.value.toFixed(1)} °C` : `${cell.value.toFixed(1)}%`;
  return `GPU ${gpu.gpu_index}: ${value} · ${cell.samples} ${sampleCountLabel(cell.samples)} · ${interval}`;
}
function sampleCountLabel(value: number): string {
  const lastTwo = value % 100;
  if (lastTwo >= 11 && lastTwo <= 14) return 'измерений';
  return value % 10 === 1 ? 'измерение' : value % 10 >= 2 && value % 10 <= 4 ? 'измерения' : 'измерений';
}

const visibleGpus = computed(() => {
  const query = search.value.trim().toLowerCase();
  return gpus.value.filter(gpu => {
    const active = (gpu.gpu_utilization ?? 0) > 0;
    const matchesActivity = activityFilter.value === 'all' || (activityFilter.value === 'active' ? active : !active);
    const searchable = `GPU ${gpu.gpu_index ?? ''} ${displayGpuName(gpu)} ${gpu.gpu_name ?? ''} ${gpu.gpu_uuid ?? ''} ${gpu.pci_bus_id ?? ''} ${gpu.gpu_index ?? ''}`.toLowerCase();
    return matchesActivity && (!query || searchable.includes(query));
  }).sort((a, b) => {
    const values: Record<typeof sortBy.value, [number, number]> = {
      index: [a.gpu_index ?? Number.MAX_SAFE_INTEGER, b.gpu_index ?? Number.MAX_SAFE_INTEGER],
      utilization: [a.gpu_utilization ?? -1, b.gpu_utilization ?? -1],
      temperature: [a.temperature ?? -1, b.temperature ?? -1],
      memory: [a.memory_used ?? -1, b.memory_used ?? -1],
      power: [a.power_usage ?? -1, b.power_usage ?? -1],
    };
    const [left, right] = values[sortBy.value];
    return sortBy.value === 'index' ? left - right : right - left;
  });
});
const selectedGpus = computed(() => selectedGpuUuids.value.map((uuid) => gpus.value.find((gpu) => gpu.gpu_uuid === uuid)).filter((gpu): gpu is GpuMetric => Boolean(gpu)));
const comparisonResolutionSeconds = computed(() => Math.max(5, ...Object.values(comparisonHistory.value).map(history => history.resolutionSeconds)));
const comparisonHistorySummary = computed(() => {
  const rows = Object.values(comparisonHistory.value);
  const count = rows.reduce((sum, item) => sum + item.points.length, 0);
  const resolution = comparisonResolutionSeconds.value;
  const step = resolution < 60 ? `${resolution} с` : resolution < 3600 ? `${resolution / 60} мин.` : `${resolution / 3600} ч.`;
  return `${rows.length}/${selectedGpus.value.length} GPU · ${count.toLocaleString('ru-RU')} точек · шаг ${step}; пропуски остаются пустыми.`;
});
const hasComparisonMeasurements = computed(() => ['gpu_utilization_percent', 'temperature_c', 'memory_used_bytes', 'power_usage_watts', 'pcie_generation_current', 'pcie_width_current']
  .some(field => hasComparisonMetric(field)));
const comparisonMetrics = [
  { key: 'utilization', label: 'Загрузка GPU', value: (gpu: GpuMetric) => display(gpu.gpu_utilization, '%') },
  { key: 'memory', label: 'Занятая VRAM / всего', value: (gpu: GpuMetric) => `${formatMemory(gpu.memory_used)} / ${formatMemory(gpu.memory_total)}` },
  { key: 'memory-free', label: 'Свободная VRAM', value: (gpu: GpuMetric) => formatMemory(gpu.memory_free) },
  { key: 'temperature', label: 'Температура', value: (gpu: GpuMetric) => display(gpu.temperature, ' °C') },
  { key: 'power', label: 'Мощность / лимит', value: (gpu: GpuMetric) => `${display(gpu.power_usage, ' Вт')} / ${display(gpu.power_limit, ' Вт')}` },
  { key: 'fan', label: 'Вентилятор', value: (gpu: GpuMetric) => display(gpu.fan_speed, '%') },
  { key: 'pstate', label: 'P-State', value: (gpu: GpuMetric) => gpu.pstate || '—' },
  { key: 'pcie', label: 'PCIe', value: (gpu: GpuMetric) => gpu.pcie_link || '—' },
  { key: 'compute', label: 'Compute Capability', value: (gpu: GpuMetric) => gpu.compute_capability || '—' },
  { key: 'driver', label: 'Драйвер NVIDIA', value: (gpu: GpuMetric) => gpu.driver_version || '—' },
];
function comparisonHistorySeries(field: string, divisor = 1): TelemetryChartSeries[] {
  return buildGpuComparisonSeries(
    selectedGpus.value.map(gpu => ({ gpu_uuid: gpu.gpu_uuid!, gpu_index: gpu.gpu_index })),
    comparisonHistory.value,
    field,
    divisor,
    Object.fromEntries(selectedGpus.value.map(gpu => [gpu.gpu_uuid, `GPU ${gpu.gpu_index} · ${displayGpuName(gpu)}`])),
  );
}
function hasComparisonMetric(field: string): boolean {
  return comparisonHistorySeries(field).some(series => series.values.some(point => point[1] !== null));
}

const clampPercent = (value?: number | null): number => Math.min(100, Math.max(0, value ?? 0));
const shortName = (value?: string): string => value?.replace('NVIDIA ', '') || 'Видеокарта';
function displayGpuName(gpu: GpuMetric): string {
  return (gpu.gpu_uuid && gpuLabels.value[gpu.gpu_uuid]?.trim()) || shortName(gpu.gpu_name);
}
const shortUuid = (value?: string): string => value ? `${value.slice(0, 15)}…${value.slice(-6)}` : '—';
const display = (value?: number | string | null, suffix = ''): string => value == null || value === 'N/A' ? '—' : `${value}${suffix}`;
const formatMemory = (mb?: number | null): string => mb == null ? '—' : mb >= 1024 ? `${(mb / 1024).toFixed(1)} ГБ` : `${mb} МБ`;
const temperatureClass = (value?: number | null): string => value == null ? '' : value >= 75 ? 'temperature-hot' : value >= 65 ? 'temperature-warm' : 'temperature-cool';

async function refresh() {
  refreshing.value = true;
  try {
    const response = await api.gpu.info();
    gpus.value = response.data.data;
    updatedAt.value = response.data.updated_at ? new Date(response.data.updated_at) : new Date();
    errorMessage.value = '';
  } catch (error) {
    console.error('Ошибка получения GPU:', error);
    errorMessage.value = 'Не удалось получить данные GPU через Host Agent.';
  } finally {
    loading.value = false;
    refreshing.value = false;
  }
}

async function loadGpuLabels(): Promise<void> {
  try {
    const response = await api.gpu.labels();
    gpuLabels.value = response.data.data.labels ?? {};
    gpuLabelDrafts.value = { ...gpuLabels.value };
  } catch (error) {
    console.error('Ошибка чтения пользовательских названий GPU:', error);
  }
}

async function saveGpuLabel(uuid: string): Promise<void> {
  const label = (gpuLabelDrafts.value[uuid] ?? '').trim();
  if (label.length > 64 || /[\u0000-\u001f\u007f]/u.test(label)) {
    labelSaveState.value = { ...labelSaveState.value, [uuid]: 'Недопустимое имя' };
    return;
  }
  labelSaveState.value = { ...labelSaveState.value, [uuid]: 'Сохраняю…' };
  try {
    const response = await api.gpu.updateLabel(uuid, label);
    gpuLabels.value = response.data.data.labels ?? {};
    gpuLabelDrafts.value = { ...gpuLabels.value };
    labelSaveState.value = { ...labelSaveState.value, [uuid]: 'Сохранено' };
  } catch (error) {
    console.error('Ошибка сохранения пользовательского названия GPU:', error);
    labelSaveState.value = { ...labelSaveState.value, [uuid]: 'Не сохранено' };
  }
}

async function loadHeatmap(range = heatmapRange.value, incremental = false): Promise<void> {
  const requestId = ++heatmapRequest;
  heatmapLoading.value = true;
  try {
    const canIncrement = incremental && heatmapLoadedPeriod === range.period && heatmapPoints.value.length > 0;
    const historyFrom = canIncrement ? nextTelemetryHistoryFrom(heatmapPoints.value, range.from) ?? range.from : range.from;
    const response = await api.telemetry.gpuHistory(historyFrom.toISOString(), range.to.toISOString(), 2000);
    if (requestId !== heatmapRequest) return;
    const rows = response.data.data ?? [];
    heatmapPoints.value = canIncrement ? mergeTelemetryHistoryRows(heatmapPoints.value, rows, range.from, ['gpu_uuid']) : rows;
    heatmapMeta.value = response.data.meta ?? null;
    heatmapUpdatedAt.value = new Date();
    heatmapLoadedPeriod = range.period;
    heatmapError.value = '';
  } catch (error) {
    if (requestId !== heatmapRequest) return;
    console.error('Ошибка чтения истории для тепловой карты GPU:', error);
    heatmapError.value = 'Не удалось прочитать историю GPU. Проверьте авторизацию и состояние collector.';
  } finally {
    if (requestId === heatmapRequest) heatmapLoading.value = false;
  }
}
async function loadGpuComparisonHistory(range = heatmapRange.value, incremental = false): Promise<void> {
  const requestId = ++comparisonHistoryRequest;
  const targets = selectedGpus.value.filter(gpu => Boolean(gpu.gpu_uuid));
  if (!compareOpen.value || targets.length < 2) {
    comparisonHistory.value = {};
    comparisonHistoryError.value = '';
    comparisonHistoryLoading.value = false;
    return;
  }
  comparisonHistoryLoading.value = true;
  const results = await Promise.allSettled(targets.map(async gpu => {
    const uuid = gpu.gpu_uuid!;
    const previous = comparisonHistory.value[uuid]?.points ?? [];
    const historyFrom = incremental ? nextTelemetryHistoryFrom(previous, range.from) ?? range.from : range.from;
    const response = await api.telemetry.oneGpuHistory(uuid, historyFrom.toISOString(), range.to.toISOString(), 2000);
    const rows = response.data.data ?? [];
    return [uuid, {
      points: incremental ? mergeTelemetryHistoryRows(previous, rows, range.from) : rows,
      resolutionSeconds: response.data.meta?.resolution_seconds ?? 5,
      aggregation: response.data.meta?.aggregation ?? 'raw',
    }] as const;
  }));
  if (requestId !== comparisonHistoryRequest) return;
  comparisonHistory.value = Object.fromEntries(results.filter((result): result is PromiseFulfilledResult<readonly [string, { points: TelemetryHistoryPoint[]; resolutionSeconds: number; aggregation: 'raw' | 'rollup' }]> => result.status === 'fulfilled').map(result => result.value));
  comparisonHistoryError.value = results.some(result => result.status === 'rejected')
    ? 'Часть GPU history недоступна; для этих карт данные не подменены значениями других GPU.'
    : '';
  comparisonHistoryLoading.value = false;
}
function applyHeatmapPeriod(range: TelemetryPeriodRange): void {
  heatmapRange.value = range;
  void loadHeatmap(range);
  if (compareOpen.value) void loadGpuComparisonHistory(range);
}

watch([compareOpen, () => selectedGpus.value.map(gpu => gpu.gpu_uuid).join(',')], ([open]) => {
  if (open) void loadGpuComparisonHistory(heatmapRange.value);
  else {
    comparisonHistoryRequest++;
    comparisonHistory.value = {};
    comparisonHistoryLoading.value = false;
  }
});

onMounted(async () => {
  void loadGpuLabels();
  await loadGpuFilterPreferences();
  if (!pageActive) return;
  void refresh();
  void loadHeatmap();
  timer = setInterval(() => {
    void refresh();
    if (heatmapPeriod.value === 'live' && document.visibilityState === 'visible') {
      heatmapRange.value = resolveTelemetryPeriod('live');
      void loadHeatmap(heatmapRange.value, true);
      if (compareOpen.value) void loadGpuComparisonHistory(heatmapRange.value, true);
    }
  }, getMonitorRefreshMs());
});
onUnmounted(() => {
  pageActive = false;
  heatmapRequest++;
  if (timer) clearInterval(timer);
  if (filterSaveTimer) clearTimeout(filterSaveTimer);
});
</script>

<style scoped>
.gpu-heatmap { margin: 0 0 14px; padding: 16px; }
.gpu-history-controls { display: grid; gap: 8px; margin: -4px 0 14px; padding: 12px 14px; }
.gpu-history-controls > div:first-child { display: flex; align-items: baseline; justify-content: space-between; gap: 10px; }
.gpu-history-controls strong { color: var(--ink); font-size: 11px; }
.gpu-history-controls small { color: var(--muted); font-size: 10px; }
.comparison-history-heading { margin-top: 18px; }
.comparison-history-heading h3 { margin: 0 0 5px; color: var(--ink); font-size: 13px; }
.comparison-history-heading p { margin: 0; color: var(--muted); font-size: 10px; }
.gpu-comparison-charts { margin-top: 12px; }
.heatmap-heading { display: flex; align-items: flex-end; justify-content: space-between; gap: 16px; margin-bottom: 12px; }
.heatmap-heading h2 { margin: 2px 0 5px; color: var(--ink); font-size: 15px; }
.heatmap-heading p:not(.eyebrow) { margin: 0; color: var(--muted); font-size: 11px; line-height: 1.45; }
.heatmap-metric { display: grid; min-width: 190px; gap: 5px; color: var(--muted); font-size: 10px; }
.heatmap-metric select { min-height: 36px; padding: 0 10px; border: 1px solid var(--line); border-radius: 9px; color: var(--ink); background: var(--surface); font-size: 11px; }
.heatmap-meta,.heatmap-footnote { margin: 0 0 9px; color: var(--muted); font-size: 10px; }
.heatmap-meta strong { color: var(--warning, #a35407); }
.heatmap-scroll { overflow-x: auto; overscroll-behavior-x: contain; }
.heatmap-axis,.heatmap-row { display: grid; grid-template-columns: minmax(110px, 160px) minmax(420px, 1fr); align-items: center; gap: 10px; min-width: 550px; }
.heatmap-axis { padding: 0 0 7px; color: var(--muted); font-size: 9px; }
.heatmap-ticks { display: flex; justify-content: space-between; }
.heatmap-row { min-height: 32px; border-top: 1px solid var(--border); }
.heatmap-gpu-label { display: grid; min-width: 0; color: var(--ink); text-decoration: none; }
.heatmap-gpu-label:hover strong { color: var(--primary); }
.heatmap-gpu-label strong { font-size: 10px; }
.heatmap-gpu-label small { overflow: hidden; color: var(--muted); font: 9px ui-monospace, SFMono-Regular, Menlo, monospace; text-overflow: ellipsis; white-space: nowrap; }
.heatmap-cells { display: grid; grid-template-columns: repeat(24,minmax(8px,1fr)); gap: 2px; padding: 4px 0; }
.heatmap-cell { min-height: 18px; border-radius: 3px; outline-offset: 1px; }
.heatmap-cell:focus-visible { outline: 2px solid var(--primary); }
.heatmap-no-data { background: repeating-linear-gradient(135deg,color-mix(in srgb,var(--muted) 15%,transparent) 0 3px,color-mix(in srgb,var(--muted) 5%,transparent) 3px 6px); }
.heatmap-legend { display: flex; align-items: center; gap: 8px; margin: 11px 0 7px; color: var(--muted); font-size: 9px; }
.heatmap-gradient { width: 120px; height: 8px; border-radius: 5px; background: linear-gradient(90deg,hsl(120 68% 46%),hsl(60 68% 46%),hsl(0 68% 46%)); }
.heatmap-legend small { margin-left: auto; }
.heatmap-footnote { margin: 0; }
.heatmap-empty { padding: 22px 10px; color: var(--muted); font-size: 11px; text-align: center; }
.gpu-toolbar { display: grid; grid-template-columns: minmax(200px, 1.5fr) repeat(2, minmax(130px, .7fr)) auto; align-items: end; gap: 12px; margin-bottom: 14px; padding: 14px; }
.gpu-compare-action { white-space: nowrap; }
.gpu-comparison { margin-bottom: 14px; padding: 16px; }
.comparison-heading { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; margin-bottom: 12px; }
.comparison-heading h2 { margin: 2px 0 5px; color: var(--ink); font-size: 15px; }
.comparison-heading p:not(.eyebrow) { margin: 0; color: var(--muted); font-size: 11px; line-height: 1.45; }
.comparison-scroll { overflow-x: auto; overscroll-behavior-x: contain; }
.gpu-compare-table { width: 100%; min-width: 520px; border-collapse: collapse; }
.gpu-compare-table th,.gpu-compare-table td { min-width: 130px; padding: 10px 12px; border-bottom: 1px solid var(--line); text-align: left; font-size: 11px; }
.gpu-compare-table thead th { color: var(--ink); background: var(--surface-muted, #f7f8fb); }
.gpu-compare-table thead th:first-child,.gpu-compare-table tbody th { min-width: 150px; color: var(--muted); font-weight: 600; }
.gpu-compare-table small { display: block; margin-top: 3px; color: var(--muted); font-size: 9px; font-weight: 400; }
.gpu-compare-select { display: flex; align-items: center; gap: 5px; margin-bottom: 7px; color: var(--muted); font-size: 10px; }
.gpu-compare-select input { accent-color: var(--primary); }
.gpu-toolbar label { display: grid; gap: 5px; color: var(--muted); font-size: 11px; font-weight: 600; }
.gpu-toolbar input, .gpu-toolbar select { width: 100%; min-height: 36px; padding: 0 10px; color: var(--ink); background: var(--surface); border: 1px solid var(--line); border-radius: 9px; font: inherit; }
.gpu-filter-reset { align-self: end; }
.gpu-filter-preference { grid-column: 1 / -1; margin: 0; color: var(--muted); font-size: 10px; }
.gpu-view-toggle { display: flex; padding: 3px; border: 1px solid var(--line); border-radius: 10px; }
.gpu-view-toggle button { min-height: 30px; padding: 0 10px; color: var(--muted); background: transparent; border: 0; border-radius: 7px; font-size: 11px; cursor: pointer; }
.gpu-view-toggle button.selected { color: var(--ink); background: var(--surface-muted, #f1f3f6); font-weight: 700; }
.gpu-table-wrap { overflow-x: auto; }
.gpu-table-scroll-hint { display: none; margin: 0; padding: 10px 12px 0; color: var(--muted); font-size: 11px; }
.gpu-table { width: 100%; border-collapse: collapse; white-space: nowrap; }
.gpu-table th, .gpu-table td { padding: 12px 14px; border-bottom: 1px solid var(--line); text-align: left; font-size: 12px; }
.gpu-table th { position: sticky; top: 0; z-index: 1; color: var(--muted); background: var(--surface); font-size: 10px; }
.gpu-table td small { display: block; margin-top: 3px; color: var(--muted); font-size: 10px; }
.gpu-label-input { display: block; width: min(100%, 240px); min-width: 130px; min-height: 30px; margin-top: 6px; padding: 4px 8px; border: 1px solid var(--line); border-radius: 7px; color: var(--ink); background: var(--surface); font: inherit; font-size: 11px; }
.gpu-label-status { display: block; margin-top: 3px; color: var(--muted); font-size: 9px; }
.gpu-table tr:last-child td { border-bottom: 0; }
.empty-table { padding: 24px; color: var(--muted); text-align: center; }
.gpu-usage-row { display: flex; justify-content: space-between; gap: 12px; margin-top: 14px; color: var(--muted, #606c7f); font-size: 10px; }
.gpu-usage-row strong { color: #3a465c; font-size: 11px; }
.gpu-card .progress-track { margin-top: 8px; }
.temperature-cool { color: #166534; background: #eaf8ef; }
.temperature-warm { color: #a35407; background: #fff5e8; }
.temperature-hot { color: #b42318; background: #fff0ee; }
.mono { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 10px; }
.gpu-history-link { display: flex; justify-content: space-between; gap: 12px; margin-top: 15px; padding-top: 12px; color: var(--primary); border-top: 1px solid var(--line); font-size: 11px; font-weight: 650; }
@media (max-width: 860px) { .gpu-toolbar { grid-template-columns: repeat(2, minmax(0, 1fr)); } .gpu-search { grid-column: 1 / -1; } .gpu-view-toggle { justify-content: center; } }
@media (max-width: 700px) { .heatmap-heading { align-items: stretch; flex-direction: column; } .heatmap-metric { min-width: 0; } .gpu-heatmap { padding: 12px; } .gpu-history-controls > div:first-child { align-items: flex-start; flex-direction: column; } }
@media (max-width: 700px) { .gpu-table-scroll-hint { display: block; } }
@media (max-width: 520px) { .gpu-toolbar { grid-template-columns: 1fr; } .gpu-search { grid-column: auto; } .gpu-view-toggle { width: 100%; } .gpu-view-toggle button { flex: 1; } }
</style>
