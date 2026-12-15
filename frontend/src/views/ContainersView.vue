<template>
  <section class="page-view">
    <header class="page-heading">
      <div class="page-heading-copy">
        <p class="eyebrow">Ресурсы контейнеров</p>
        <h1 class="page-title">Docker-контейнеры</h1>
        <p class="page-description">Данные cgroup v2 и ограниченного списка Docker-контейнеров, доступного только для чтения: ресурсы, состояние и сетевые счётчики.</p>
      </div>
      <div class="page-actions">
        <span class="updated-note">{{ sampledAt ? `Измерено ${formatTime(sampledAt)}` : 'Нет измерений' }}</span>
        <button class="button button-secondary" :disabled="loading" @click="refresh"><RefreshCw :size="15" :class="{ spinning: loading }" /> Обновить</button>
      </div>
    </header>

    <div class="alert alert-info"><ShieldCheck :size="17" /><span>Веб-приложение и Host Agent не имеют доступа к Docker socket. Отдельная системная служба читает только метаданные контейнеров из заранее разрешённых Compose-проектов и передаёт Host Agent ограниченный набор полей. При недоступности этой службы данные cgroup продолжают собираться; сведения Docker отмечаются как недоступные.</span></div>
    <div v-if="errorMessage" class="alert alert-error" role="alert"><TriangleAlert :size="17" />{{ errorMessage }}</div>

    <div v-if="loading && !containers.length" class="surface loading-state"><div><div class="spinner" /><span>Читаю cgroup v2…</span></div></div>
    <template v-else>
      <div v-if="containers.length" class="container-grid">
        <article v-for="(container, index) in containers" :key="container.container_id" class="info-card container-card">
          <div class="container-heading">
            <div class="container-id-wrap">
              <span class="container-mark" :style="{ backgroundColor: colorFor(container.container_id, index) }" aria-hidden="true" />
              <div><p class="eyebrow">{{ container.docker_metadata_available ? 'Docker · ' + container.container_id.slice(0, 12) : 'cgroup v2 · ' + container.container_id.slice(0, 12) }}</p><h2 :title="container.docker_name || container.container_id">{{ container.docker_name || container.container_id }}</h2></div>
            </div>
            <span class="status-badge" :class="containerStatusClass(container)">{{ containerStatus(container) }}</span>
          </div>
          <p v-if="container.docker_image" class="container-image" :title="container.docker_image">{{ container.docker_image }}</p>
          <dl class="container-metrics">
            <div><dt>Проверка состояния</dt><dd>{{ dockerHealthLabel(container.docker_health) }}</dd></div>
            <div><dt>Перезапуски Docker</dt><dd>{{ valueText(container.docker_restart_count) }}</dd></div>
            <div><dt>Работает с</dt><dd>{{ container.docker_started_at ? formatTime(new Date(container.docker_started_at)) : 'Недоступно' }}</dd></div>
            <div><dt>Сеть RX / TX</dt><dd>{{ bytesText(container.network_rx_bytes_total) }} / {{ bytesText(container.network_tx_bytes_total) }}</dd></div>
            <div><dt>Память</dt><dd>{{ bytesText(container.memory_current_bytes) }}</dd></div>
            <div><dt>Лимит памяти</dt><dd>{{ limitText(container.memory_limit_bytes) }}</dd></div>
            <div><dt>Процессы</dt><dd>{{ valueText(container.pids_current) }} / {{ countLimitText(container.pids_limit) }}</dd></div>
            <div><dt>CPU-время</dt><dd>{{ cpuTimeText(container.cpu_usage_usec) }}</dd></div>
            <div><dt>Прочитано</dt><dd>{{ bytesText(container.io_read_bytes_total) }}</dd></div>
            <div><dt>Записано</dt><dd>{{ bytesText(container.io_written_bytes_total) }}</dd></div>
            <div><dt>Чтение / запись</dt><dd>{{ valueText(container.io_read_operations_total) }} / {{ valueText(container.io_write_operations_total) }}</dd></div>
            <div><dt>Время ограничения CPU</dt><dd>{{ cpuTimeText(container.cpu_throttled_usec) }}</dd></div>
          </dl>
        </article>
      </div>
      <div v-else class="surface loading-state">Источник cgroup v2 не сообщил Docker scope за последнее измерение.</div>

      <section class="container-transition-section" aria-labelledby="container-transitions-heading">
        <div class="section-heading container-history-heading">
          <div><h2 id="container-transitions-heading">Переходы наблюдения cgroup</h2><p>Появление scope, прекращение наблюдения и изменение наличия процессов по соседним полным снимкам.</p></div>
        </div>
        <div v-if="transitionError" class="alert alert-error" role="alert"><TriangleAlert :size="17" />{{ transitionError }}</div>
        <div v-else-if="!transitions.length" class="surface transition-empty">В выбранном периоде не зафиксированы переходы между полными снимками cgroup.</div>
        <ol v-else class="surface transition-list">
          <li v-for="(event, index) in transitions" :key="`${event.container_id}:${event.event_type}:${event.observed_at}`">
            <span class="transition-dot" :style="{ backgroundColor: colorFor(event.container_id, index) }" aria-hidden="true" />
            <div class="transition-content">
              <strong>{{ transitionLabel(event) }}</strong>
              <code>{{ event.container_id }}</code>
              <span>{{ formatTime(new Date(event.previous_sampled_at)) }} — {{ formatTime(new Date(event.observed_at)) }}</span>
            </div>
            <small>определено между снимками · {{ event.sample_gap_seconds }} с</small>
          </li>
        </ol>
        <p v-if="transitionHasMore" class="container-source-note">Показана первая страница событий; сузьте период, чтобы увидеть остальные.</p>
        <p class="container-source-note">Это наблюдаемые переходы cgroup v2, а не подтверждённые события Docker create/delete. Интервал обозначает границы обнаружения; если снимки разделяет более 45 секунд, переход не выводится.</p>
      </section>

      <div class="section-heading container-history-heading">
        <div><h2>История ресурсов контейнеров</h2><p>Накопительные CPU и I/O счётчики; скорости выводятся только между соседними измерениями без сброса.</p></div>
        <span class="updated-note">{{ historyUpdatedAt ? `Обновлено ${formatTime(historyUpdatedAt)}` : 'История не загружена' }}</span>
      </div>
      <TelemetryPeriodControl v-model="period" :busy="historyLoading" storage-key="telemetry_container_period" @apply="applyHistoryRange" />
      <div v-if="historyError" class="alert alert-error" role="alert"><TriangleAlert :size="17" />{{ historyError }}</div>
      <p v-if="containerChartEvents.length" class="container-source-note">Вертикальные отметки показывают границы интервалов обнаружения cgroup-переходов, а не точное время Docker-события.</p>
      <div class="telemetry-chart-grid">
        <TelemetryLineChart title="Память cgroup" subtitle="Измеренные значения памяти каждой наблюдаемой группы" unit="ГиБ" :series="memorySeries" :events="containerChartEvents" :min="0" :expected-interval-seconds="resolutionSeconds" />
        <TelemetryLineChart title="CPU cgroup" subtitle="Загрузка одного ядра по приращению cpu.stat; сбросы и большие пропуски не соединяются" unit="% одного ядра" :series="cpuSeries" :events="containerChartEvents" :min="0" :expected-interval-seconds="resolutionSeconds" />
        <TelemetryLineChart title="Блочный I/O cgroup" subtitle="Скорость read/write по реальным счётчикам io.stat; это не сетевой трафик" unit="МиБ/с" :series="ioSeries" :events="containerChartEvents" :min="0" :expected-interval-seconds="resolutionSeconds" />
        <TelemetryLineChart title="Сетевой трафик контейнеров" subtitle="Скорость рассчитана по приращению Docker RX/TX-счётчиков; сбросы и пропуски не интерполируются" unit="МиБ/с" :series="networkSeries" :events="containerChartEvents" :min="0" :expected-interval-seconds="resolutionSeconds" />
      </div>
      <p class="container-source-note">Сетевые счётчики и состояние Docker доступны только для Compose-проектов из разрешённого списка. Для остановленных контейнеров CPU, память и I/O остаются недоступными; исторические значения не продлеваются до текущего времени.</p>
    </template>
  </section>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { RefreshCw, ShieldCheck, TriangleAlert } from 'lucide-vue-next';
import api from '@/api/api';
import { formatTime } from '@/utils/timezone.mjs';
import type { ContainerCgroupSnapshot, ContainerScopeTransition, TelemetryHistoryPoint } from '@/api/api';
import TelemetryLineChart, { type TelemetryChartSeries } from '@/components/TelemetryLineChart.vue';
import TelemetryPeriodControl from '@/components/TelemetryPeriodControl.vue';
import { getMonitorRefreshMs } from '@/utils/preferences';
import { resolveTelemetryPeriod, type TelemetryPeriodRange } from '@/utils/telemetryPeriod';
import { selectContainerScopeChartEvents } from '@/utils/containerScopeChartEvents.mjs';
import { mergeTelemetryHistoryRows, nextTelemetryHistoryFrom } from '@/utils/incrementalTelemetryHistory.mjs';

const loading = ref(true);
const historyLoading = ref(false);
const containers = ref<ContainerCgroupSnapshot[]>([]);
const history = ref<TelemetryHistoryPoint[]>([]);
const transitions = ref<ContainerScopeTransition[]>([]);
const sampledAt = ref<Date | null>(null);
const historyUpdatedAt = ref<Date | null>(null);
const errorMessage = ref('');
const historyError = ref('');
const transitionError = ref('');
const transitionHasMore = ref(false);
const period = ref(localStorage.getItem('telemetry_container_period') || '1h');
const selectedRange = ref(resolveTelemetryPeriod(period.value));
const resolutionSeconds = ref(10);
let timer: ReturnType<typeof setInterval> | undefined;
const palette = ['#3366cc', '#ea580c', '#059669', '#8b5cf6', '#db2777', '#0891b2', '#65a30d', '#be123c', '#0f766e'];

const memorySeries = computed(() => buildMemorySeries());
const cpuSeries = computed(() => buildCpuSeries());
const ioSeries = computed(() => buildIoSeries());
const networkSeries = computed(() => buildNetworkSeries());
const containerChartEvents = computed(() => selectContainerScopeChartEvents(
  transitions.value, selectedRange.value.from, selectedRange.value.to, 8,
));

function numeric(value: unknown): number | null {
  if (value === null || value === undefined || value === '') return null;
  const parsed = Number(value);
  return Number.isFinite(parsed) ? parsed : null;
}
function colorFor(id: string, index: number): string {
  let hash = 0;
  for (const char of id) hash = ((hash << 5) - hash + char.charCodeAt(0)) | 0;
  return palette[(Math.abs(hash) + index) % palette.length];
}
function isPopulated(value: unknown): boolean { return value === true || value === 1 || value === '1'; }
function containerStatus(container: ContainerCgroupSnapshot): string {
  if (container.docker_metadata_available && container.docker_state) {
    const labels: Record<string, string> = {
      running: 'Работает', created: 'Создан', restarting: 'Перезапускается',
      paused: 'Приостановлен', exited: 'Завершён', dead: 'Остановлен', removing: 'Удаляется',
    };
    return labels[container.docker_state] ?? 'Неизвестное состояние';
  }
  if (container.scope_populated === null || container.scope_populated === undefined) return 'Метаданные Docker недоступны';
  return isPopulated(container.scope_populated) ? 'Есть процессы' : 'Пустая группа';
}
function dockerHealthLabel(value: string | null): string {
  if (value === 'healthy') return 'Проверка пройдена';
  if (value === 'unhealthy') return 'Ошибка проверки';
  if (value === 'starting') return 'Проверяется';
  if (value === 'not_configured') return 'Не настроена';
  return 'Недоступно';
}
function containerStatusClass(container: ContainerCgroupSnapshot): string {
  const state = container.docker_state;
  if (state === 'running' || isPopulated(container.scope_populated)) return 'status-active';
  if (state === 'exited' || state === 'dead' || container.scope_populated === false || container.scope_populated === 0) return 'status-inactive';
  return 'status-unknown';
}
function transitionLabel(event: ContainerScopeTransition): string {
  if (event.event_type === 'appeared_in_cgroup') return 'Scope впервые замечен';
  if (event.event_type === 'no_longer_observed') return 'Scope перестал наблюдаться';
  return isPopulated(event.scope_populated) ? 'В scope появились процессы' : 'Scope стал пустым';
}
function bytesText(value: unknown): string { const bytes = numeric(value); if (bytes === null) return 'Недоступно'; if (bytes < 1024 ** 3) return `${(bytes / 1024 ** 2).toFixed(0)} МиБ`; return `${(bytes / 1024 ** 3).toFixed(2)} ГиБ`; }
function limitText(value: unknown): string { const number = numeric(value); return number === null ? 'Без лимита / нет данных' : bytesText(number); }
function countLimitText(value: unknown): string { const number = numeric(value); return number === null ? 'Без лимита / нет данных' : new Intl.NumberFormat('ru-RU').format(number); }
function valueText(value: unknown): string { const number = numeric(value); return number === null ? 'Недоступно' : new Intl.NumberFormat('ru-RU').format(number); }
function cpuTimeText(value: unknown): string { const microseconds = numeric(value); return microseconds === null ? 'Недоступно' : `${(microseconds / 3_600_000_000).toFixed(2)} ч`; }
function ids(): string[] { return [...new Set([...containers.value.map(item => item.container_id), ...history.value.map(item => String(item.container_id ?? ''))].filter(Boolean))].sort(); }

function buildMemorySeries(): TelemetryChartSeries[] {
  return ids().map((id, index) => ({
    name: id.slice(0, 12), color: colorFor(id, index),
    values: history.value.filter(row => row.container_id === id).map(row => {
      const bytes = numeric(row.memory_current_bytes);
      return [row.sampled_at, bytes === null ? null : bytes / 1024 ** 3] as [string, number | null];
    }),
  }));
}
function buildCpuSeries(): TelemetryChartSeries[] {
  return ids().map((id, index) => {
    const rows = history.value.filter(row => row.container_id === id).sort((a, b) => Date.parse(a.sampled_at) - Date.parse(b.sampled_at));
    const values: Array<[string, number | null]> = [];
    for (let cursor = 1; cursor < rows.length; cursor++) {
      const rolledDelta = numeric(rows[cursor].cpu_usage_usec_delta);
      const rolledBucket = numeric(rows[cursor].bucket_seconds);
      const rolledResets = Number(rows[cursor].cpu_usage_usec_counter_resets ?? 0);
      if (rolledBucket !== null) {
        values.push([rows[cursor].sampled_at, rolledDelta !== null && rolledResets === 0 && rolledBucket > 0 ? rolledDelta / rolledBucket / 10_000 : null]);
        continue;
      }
      const previous = numeric(rows[cursor - 1].cpu_usage_usec);
      const current = numeric(rows[cursor].cpu_usage_usec);
      const elapsedSeconds = (Date.parse(rows[cursor].sampled_at) - Date.parse(rows[cursor - 1].sampled_at)) / 1000;
      values.push([rows[cursor].sampled_at, previous !== null && current !== null && current >= previous && elapsedSeconds > 0 ? (current - previous) / elapsedSeconds / 10_000 : null]);
    }
    return { name: id.slice(0, 12), color: colorFor(id, index), values };
  });
}
function buildIoSeries(): TelemetryChartSeries[] {
  return ids().flatMap((id, index) => {
    const rows = history.value.filter(row => row.container_id === id).sort((a, b) => Date.parse(a.sampled_at) - Date.parse(b.sampled_at));
    return [
      { key: 'io_read_bytes_total', label: 'чтение', color: colorFor(id, index) },
      { key: 'io_written_bytes_total', label: 'запись', color: palette[(index + 4) % palette.length] },
    ].map(({ key, label, color }) => {
      const values: Array<[string, number | null]> = [];
      for (let cursor = 1; cursor < rows.length; cursor++) {
        const bucket = numeric(rows[cursor].bucket_seconds);
        const rolled = numeric(rows[cursor][`${key}_delta`]);
        if (bucket !== null) {
          const resets = Number(rows[cursor][`${key}_counter_resets`] ?? 0);
          values.push([rows[cursor].sampled_at, rolled !== null && resets === 0 && bucket > 0 ? rolled / bucket / 1024 ** 2 : null]);
          continue;
        }
        const before = numeric(rows[cursor - 1][key]);
        const after = numeric(rows[cursor][key]);
        const elapsed = (Date.parse(rows[cursor].sampled_at) - Date.parse(rows[cursor - 1].sampled_at)) / 1000;
        values.push([rows[cursor].sampled_at, before !== null && after !== null && after >= before && elapsed > 0 ? (after - before) / elapsed / 1024 ** 2 : null]);
      }
      return { name: `${id.slice(0, 8)} · ${label}`, color, values };
    });
  });
}
function buildNetworkSeries(): TelemetryChartSeries[] {
  return ids().flatMap((id, index) => {
    const rows = history.value.filter(row => row.container_id === id).sort((a, b) => Date.parse(a.sampled_at) - Date.parse(b.sampled_at));
    return [
      { key: 'network_rx_bytes_total', label: 'RX', color: colorFor(id, index) },
      { key: 'network_tx_bytes_total', label: 'TX', color: palette[(index + 5) % palette.length] },
    ].map(({ key, label, color }) => {
      const values: Array<[string, number | null]> = [];
      for (let cursor = 1; cursor < rows.length; cursor++) {
        const bucket = numeric(rows[cursor].bucket_seconds);
        const rolled = numeric(rows[cursor][`${key}_delta`]);
        if (bucket !== null) {
          const resets = Number(rows[cursor][`${key}_counter_resets`] ?? 0);
          values.push([rows[cursor].sampled_at, rolled !== null && resets === 0 && bucket > 0 ? rolled / bucket / 1024 ** 2 : null]);
          continue;
        }
        const before = numeric(rows[cursor - 1][key]);
        const after = numeric(rows[cursor][key]);
        const elapsed = (Date.parse(rows[cursor].sampled_at) - Date.parse(rows[cursor - 1].sampled_at)) / 1000;
        values.push([rows[cursor].sampled_at, before !== null && after !== null && after >= before && elapsed > 0 ? (after - before) / elapsed / 1024 ** 2 : null]);
      }
      return { name: `${(containers.value.find(container => container.container_id === id)?.docker_name || id.slice(0, 8))} · ${label}`, color, values };
    });
  });
}

async function refresh(): Promise<void> {
  loading.value = true;
  try {
    const result = await api.telemetry.containersLatest();
    containers.value = result.data.data ?? [];
    sampledAt.value = result.data.meta?.sampled_at ? new Date(result.data.meta.sampled_at) : null;
    errorMessage.value = '';
  } catch (error) {
    console.error('Ошибка cgroup inventory:', error);
    errorMessage.value = 'Не удалось прочитать снимок контейнеров. В интерфейсе не подставляются демонстрационные значения.';
  } finally { loading.value = false; }
}
async function loadHistory(range = selectedRange.value, incremental = false): Promise<void> {
  historyLoading.value = true;
  selectedRange.value = range;
  const historyFrom = incremental ? nextTelemetryHistoryFrom(history.value, range.from) ?? range.from : range.from;
  const from = historyFrom.toISOString();
  const to = range.to.toISOString();
  const [historyResult, transitionResult] = await Promise.allSettled([
    api.telemetry.containersHistory(from, to, 1500),
    api.telemetry.containerTransitions(from, to, 200),
  ]);
  if (historyResult.status === 'fulfilled') {
    const rows = historyResult.value.data.data ?? [];
    history.value = incremental ? mergeTelemetryHistoryRows(history.value, rows, range.from, ['container_id']) : rows;
    resolutionSeconds.value = historyResult.value.data.meta?.resolution_seconds ?? 10;
    historyUpdatedAt.value = new Date();
    historyError.value = '';
  } else {
    console.error('Ошибка истории cgroup:', historyResult.reason);
    historyError.value = 'Не удалось загрузить сохранённую историю cgroup.';
  }
  if (transitionResult.status === 'fulfilled') {
    transitions.value = transitionResult.value.data.data ?? [];
    transitionHasMore.value = transitionResult.value.data.meta?.has_more ?? false;
    transitionError.value = '';
  } else {
    console.error('Ошибка переходов cgroup:', transitionResult.reason);
    transitionError.value = 'Не удалось загрузить историю наблюдаемых переходов cgroup.';
  }
  historyLoading.value = false;
}
function applyHistoryRange(range: TelemetryPeriodRange): void { selectedRange.value = range; void loadHistory(range); }
onMounted(() => {
  void refresh();
  void loadHistory();
  timer = setInterval(() => {
    void refresh();
    if (period.value === 'live') void loadHistory(resolveTelemetryPeriod('live'), true);
  }, getMonitorRefreshMs());
});
onUnmounted(() => { if (timer) clearInterval(timer); });
</script>

<style scoped>
.container-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 390px), 1fr)); gap: 14px; }
.container-card { min-width: 0; }
.status-unknown { color: #64748b; background: #f1f4f8; }
.container-heading { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; margin-bottom: 16px; }
.container-id-wrap { display: flex; align-items: flex-start; gap: 10px; min-width: 0; }
.container-mark { flex: 0 0 10px; width: 10px; height: 10px; margin-top: 5px; border-radius: 50%; }
.container-id-wrap h2 { margin: 0; overflow-wrap: anywhere; font-size: 15px; }
.container-image { margin: -7px 0 14px 20px; overflow-wrap: anywhere; color: var(--muted); font-size: 11px; }
.container-id-wrap .eyebrow { margin: 0 0 5px; }
.container-metrics { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; margin: 0; padding-top: 14px; border-top: 1px solid #e8ebf0; }
.container-metrics div { min-width: 0; }
.container-metrics dt { color: var(--muted); font-size: 11px; }
.container-metrics dd { margin: 4px 0 0; color: var(--text); font-size: 12px; font-weight: 650; overflow-wrap: anywhere; }
.container-history-heading { margin-top: 24px; }
.container-transition-section { margin-top: 24px; }
.transition-empty { padding: 18px; color: var(--muted); font-size: 12px; }
.transition-list { display: grid; gap: 0; margin: 0; padding: 4px 16px; list-style: none; }
.transition-list li { display: grid; grid-template-columns: 10px minmax(0, 1fr) auto; align-items: start; gap: 12px; padding: 12px 0; border-bottom: 1px solid var(--border); }
.transition-list li:last-child { border-bottom: 0; }
.transition-dot { width: 9px; height: 9px; margin-top: 4px; border-radius: 50%; }
.transition-content { display: grid; min-width: 0; gap: 4px; }
.transition-content strong { font-size: 12px; }
.transition-content code { overflow-wrap: anywhere; color: var(--muted); font-size: 10px; }
.transition-content span, .transition-list small { color: var(--muted); font-size: 10px; }
.transition-list small { text-align: right; }
.container-source-note { margin: 12px 0; color: #64748b; font-size: 11px; line-height: 1.6; }
@media (max-width: 520px) { .container-heading { flex-direction: column; } .container-metrics { grid-template-columns: repeat(2, minmax(0, 1fr)); } .transition-list li { grid-template-columns: 10px minmax(0, 1fr); }.transition-list small { grid-column: 2; text-align: left; } }
</style>
