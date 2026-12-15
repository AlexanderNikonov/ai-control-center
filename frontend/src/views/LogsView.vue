<template>
  <section class="page-view">
    <header class="page-heading">
      <div class="page-heading-copy">
        <p class="eyebrow">Диагностика инфраструктуры</p>
        <h1 class="page-title">Журналы и события</h1>
      <p class="page-description">Предупреждения, ошибки контейнеров и нормализованные аппаратные события из разрешённых источников.</p>
      </div>
      <div class="page-actions">
        <span class="updated-note">{{ updatedAt ? `Обновлено ${formatTime(updatedAt)}` : 'Нет измерений' }}</span>
        <button class="button button-secondary" :disabled="loading" @click="load"><RefreshCw :size="15" :class="{ spinning: loading }" /> Обновить</button>
      </div>
    </header>

    <div class="alert alert-info"><ShieldCheck :size="17" /><span>Host Agent читает systemd-journal, нормализованные предупреждения и ошибки девяти разрешённых Docker-контейнеров, а также события NVIDIA Xid и PCIe AER. Текст контейнерных строк классифицируется в памяти и сразу отбрасывается. Исходный текст журналов, запросы, ответы, токены и аргументы команд не передаются в панель и не сохраняются.</span></div>
    <div v-if="errorMessage" class="alert alert-error" role="alert"><TriangleAlert :size="17" />{{ errorMessage }}</div>

    <div class="log-filters surface">
      <label>Уровень
        <select v-model="severity" @change="load">
          <option value="">Все уровни</option>
          <option value="warning">Предупреждение</option>
          <option value="error">Ошибка</option>
          <option value="critical">Критическое</option>
        </select>
      </label>
      <label>Служба
        <select v-model="unit" @change="load">
          <option value="">Все службы</option>
          <option v-for="service in units" :key="service" :value="service">{{ service }}</option>
        </select>
      </label>
      <label class="log-search-label">Поиск по метаданным
        <input v-model="search" type="search" maxlength="100" placeholder="Код события, служба или MESSAGE_ID" @keydown.enter="load" />
      </label>
      <button class="button button-primary log-search-button" :disabled="loading" @click="load"><Search :size="15" /> Найти</button>
    </div>
    <TelemetryPeriodControl v-model="period" :busy="loading" storage-key="journal_events_period" @apply="applyPeriod" />

    <div class="events-summary surface">
      <div><span class="eyebrow">Показано событий</span><strong>{{ events.length }}</strong></div>
      <span class="updated-note">Источники: systemd, Docker и ядро · {{ periodLabel }} · список до 500, экспорт всего периода</span>
      <div class="export-actions">
        <button class="button button-secondary" :disabled="exporting !== '' || !events.length" @click="downloadExport('csv')"><Download :size="15" />{{ exporting === 'csv' ? 'Готовлю CSV…' : 'CSV всего периода' }}</button>
        <button class="button button-secondary" :disabled="exporting !== '' || !events.length" @click="downloadExport('json')">{{ exporting === 'json' ? 'Готовлю JSON…' : 'JSON всего периода' }}</button>
      </div>
    </div>
    <p v-if="exportError" class="export-error" role="alert">{{ exportError }}</p>
    <p v-if="navigationMessage" class="alert alert-info" role="status">{{ navigationMessage }}</p>
    <div v-if="loading && !events.length" class="surface loading-state"><div><div class="spinner" /><span>Читаю сохранённые события…</span></div></div>
    <div v-else-if="events.length" class="event-list">
      <article v-for="(event, index) in events" :key="`${event.occurred_at}:${event.event_code}:${index}`" class="surface event-card">
        <div class="event-severity" :class="`severity-${event.severity}`"><span class="severity-dot" />{{ severityLabel(event.severity) }}</div>
        <div class="event-copy">
          <strong>{{ event.source_unit }}</strong>
          <p>{{ event.message }}</p>
          <small v-if="event.source_unit === 'kernel' || event.source_unit.startsWith('docker:')">{{ event.event_code }}</small>
          <small v-if="event.message_id">MESSAGE_ID: {{ event.message_id }}</small>
        </div>
        <time :datetime="event.occurred_at">{{ dateText(event.occurred_at) }}</time>
        <button class="button button-secondary event-related-action" type="button" :disabled="navigatingKey === eventKey(event)" @click="openRelatedHistory(event)">
          {{ navigatingKey === eventKey(event) ? 'Открываю историю…' : relatedActionLabel(event) }}
        </button>
      </article>
    </div>
    <div v-else class="surface loading-state">Событий подходящего уровня за выбранный период не найдено.</div>
  </section>
</template>

<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { Download, RefreshCw, Search, ShieldCheck, TriangleAlert } from 'lucide-vue-next';
import api from '@/api/api';
import { formatDateTime, formatTime } from '@/utils/timezone.mjs';
import type { GpuMetric, JournalEvent } from '@/api/api';
import TelemetryPeriodControl from '@/components/TelemetryPeriodControl.vue';
import { publishSharedTelemetryPeriod, resolveTelemetryPeriod, telemetryPeriodOptions, type TelemetryPeriodRange } from '@/utils/telemetryPeriod';
import { downloadAuthorizedFile } from '@/utils/downloadAuthorized.mjs';
import { gpuRouteForJournalEvent, journalEventHistoryRange, serviceRouteForJournalEvent } from '@/utils/journalEventNavigation.mjs';

const units = [
  'kernel',
  'ai-llama-server.service', 'ai-gpu-resource-gate.service', 'ai-gpu-health-monitor.service',
  'ai-comfyui.service', 'ai-vision-api.service', 'docker.service', 'ai-control-center-host-agent.service',
  'ai-audio-api.service', 'ai-embedding-api.service', 'ai-laravel-demo.service', 'mariadb.service',
  'docker:ai-control-center-web-1', 'docker:ai-control-center-backend-1',
  'docker:ai-control-center-worker-1', 'docker:ai-control-center-scheduler-1',
  'docker:ai-control-center-telemetry-collector-1', 'docker:ai-control-center-redis-1',
  'docker:ai-control-center-mariadb-1', 'docker:open-webui', 'docker:searxng',
];
const events = ref<JournalEvent[]>([]);
const period = ref(localStorage.getItem('journal_events_period') || '24h');
const range = ref(resolveTelemetryPeriod(period.value));
const severity = ref('');
const unit = ref('');
const search = ref('');
const updatedAt = ref<Date | null>(null);
const loading = ref(false);
const exporting = ref<'' | 'csv' | 'json'>('');
const exportError = ref('');
const errorMessage = ref('');
const periodLabel = ref('Последние 24 часа');
const navigationMessage = ref('');
const navigatingKey = ref('');
const router = useRouter();

async function load(): Promise<void> {
  loading.value = true;
  try {
    const response = await api.telemetry.journalEvents({
      from: range.value.from.toISOString(), to: range.value.to.toISOString(),
      severity: severity.value || undefined, unit: unit.value || undefined,
      q: search.value.trim() || undefined, limit: 500,
    });
    events.value = response.data.data ?? [];
    updatedAt.value = new Date();
    errorMessage.value = '';
  } catch (error) {
    console.error('Ошибка чтения нормализованных событий журналов:', error);
    errorMessage.value = 'Не удалось получить сохранённые события. Проверьте состояние collector и Host Agent.';
  } finally { loading.value = false; }
}
function applyPeriod(next: TelemetryPeriodRange): void {
  range.value = next;
  periodLabel.value = telemetryPeriodOptions.find(([value]) => value === period.value)?.[1] ?? 'Выбранный период';
  void load();
}
function severityLabel(value: string): string { return ({ warning: 'Предупреждение', error: 'Ошибка', critical: 'Критическое' } as Record<string, string>)[value] || value; }
function dateText(value: string): string { const date = new Date(value); return Number.isNaN(date.getTime()) ? 'Недоступно' : formatDateTime(date, { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', second: '2-digit' }); }
function eventKey(event: JournalEvent): string { return `${event.occurred_at}:${event.event_code}:${event.source_unit}`; }
function relatedActionLabel(event: JournalEvent): string {
  if (event.source_unit === 'kernel') return 'Графики GPU ±15 мин.';
  return serviceRouteForJournalEvent(event.source_unit) ? 'История службы ±15 мин.' : 'Системная история ±15 мин.';
}
async function openRelatedHistory(event: JournalEvent): Promise<void> {
  const eventRange = journalEventHistoryRange(event.occurred_at, 15);
  if (!eventRange) {
    navigationMessage.value = 'Не удалось построить временной диапазон для этого события.';
    return;
  }
  const key = eventKey(event);
  navigatingKey.value = key;
  navigationMessage.value = '';
  let destination = '/system';
  try {
    if (event.source_unit === 'kernel') {
      try {
        const response = await api.gpu.info();
        const inventory = (response.data.data ?? []) as GpuMetric[];
        destination = gpuRouteForJournalEvent(event.event_code, inventory) ?? '/system';
        if (destination === '/system') navigationMessage.value = 'BDF события не связан однозначно с GPU UUID; открываю системную историю без привязки к карте.';
      } catch {
        navigationMessage.value = 'Инвентаризация GPU сейчас недоступна; открываю системную историю без привязки к карте.';
      }
    } else {
      destination = serviceRouteForJournalEvent(event.source_unit) ?? '/system';
    }
    publishSharedTelemetryPeriod(eventRange, 'journal_events_period');
    await router.push(destination);
  } catch {
    navigationMessage.value = 'Не удалось открыть историю; попробуйте выбрать период вручную.';
  } finally {
    navigatingKey.value = '';
  }
}
async function downloadExport(format: 'csv' | 'json'): Promise<void> {
  if (exporting.value || !events.value.length) return;
  exporting.value = format;
  exportError.value = '';
  const token = localStorage.getItem('auth_token');
  const url = api.telemetry.journalExportUrl({
    from: range.value.from.toISOString(), to: range.value.to.toISOString(),
    severity: severity.value || undefined, unit: unit.value || undefined,
    q: search.value.trim() || undefined, format,
  });
  const filename = `journal-events-${range.value.from.toISOString().slice(0, 10)}-${range.value.to.toISOString().slice(0, 10)}.${format}`;
  try { await downloadAuthorizedFile({ url, filename, token }); }
  catch (error) {
    if (error instanceof DOMException && error.name === 'AbortError') return;
    exportError.value = error instanceof Error ? error.message : 'Не удалось скачать экспорт. Повторите попытку.';
  } finally { exporting.value = ''; }
}
onMounted(() => { periodLabel.value = telemetryPeriodOptions.find(([value]) => value === period.value)?.[1] ?? 'Выбранный период'; void load(); });
</script>

<style scoped>
.log-filters { display: flex; flex-wrap: wrap; align-items: end; gap: 14px; margin-bottom: 12px; padding: 14px 16px; }
.log-filters label { display: grid; gap: 6px; min-width: 220px; color: var(--muted, #64748b); font-size: 12px; }
.log-filters select, .log-filters input { min-height: 38px; max-width: 100%; padding: 0 10px; border: 1px solid var(--border, #d8deea); border-radius: 9px; color: var(--ink, #172033); background: var(--surface, #fff); }
.log-filters .log-search-label { flex: 1 1 320px; min-width: min(320px, 100%); }
.log-search-button { min-height: 38px; }
.events-summary { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin: 14px 0; padding: 14px 16px; }
.events-summary > div { display: grid; gap: 5px; }
.export-actions { display: flex; flex-wrap: wrap; gap: 8px; }
.export-error { color: var(--danger, #b42318); font-size: 11px; }
.events-summary strong { font-size: 24px; }
.event-list { display: grid; gap: 10px; }
.event-card { display: grid; grid-template-columns: 150px minmax(0, 1fr) auto; align-items: start; gap: 16px; padding: 15px 16px; }
.event-severity { display: inline-flex; align-items: center; gap: 8px; font-size: 12px; font-weight: 650; }
.severity-dot { width: 9px; height: 9px; border-radius: 50%; background: currentColor; }
.severity-warning { color: #a16207; }
.severity-error { color: #c2410c; }
.severity-critical { color: #b91c1c; }
.event-copy { min-width: 0; }
.event-copy strong { overflow-wrap: anywhere; color: var(--ink, #172033); font-size: 13px; }
.event-copy p { margin: 5px 0 0; color: var(--muted, #64748b); font-size: 12px; line-height: 1.5; }
.event-copy small { display: block; margin-top: 6px; color: var(--muted, #64748b); font: 11px ui-monospace, SFMono-Regular, Menlo, monospace; overflow-wrap: anywhere; }
.event-card time { color: var(--muted, #64748b); font-size: 11px; text-align: right; white-space: nowrap; }
.event-related-action { grid-column: 2 / -1; justify-self: start; min-height: 34px; }
@media (max-width: 700px) { .event-card { grid-template-columns: 1fr; gap: 8px; } .event-card time { text-align: left; } .event-related-action { grid-column: 1; } }
@media (max-width: 480px) { .log-filters label { min-width: 100%; } .events-summary { align-items: flex-start; flex-direction: column; } .events-summary .button { width: 100%; justify-content: center; } .export-actions { width: 100%; flex-direction: column; } }
</style>
