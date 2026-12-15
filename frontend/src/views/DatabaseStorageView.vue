<template>
  <section class="page-view">
    <header class="page-heading">
      <div class="page-heading-copy">
        <p class="eyebrow">Администрирование / данные</p>
        <h1 class="page-title">База и хранение</h1>
        <p class="page-description">Размер MariaDB, оценка роста и сроки хранения телеметрии.</p>
      </div>
      <button class="button button-secondary refresh-button" :disabled="loading" @click="load(false)">
        <RefreshCw :size="16" :class="{ spinning: loading }" /> Обновить
      </button>
    </header>

    <div v-if="errorMessage" class="alert alert-error" role="alert"><TriangleAlert :size="17" />{{ errorMessage }}</div>
    <div v-if="!isAdmin && !loading" class="alert alert-warning" role="status">
      <ShieldAlert :size="17" /><span>Этот раздел доступен только администраторам.</span>
    </div>
    <template v-else-if="isAdmin">
      <div v-if="report?.availability !== 'available'" class="alert alert-info" role="status">
        <Database :size="17" /><span>{{ report?.reason || 'Загружаю сведения о MariaDB…' }}</span>
      </div>

      <div class="metric-grid" aria-label="Сводка базы и дискового пространства">
        <article class="metric-card"><span>MariaDB</span><strong>{{ report?.data.schema || 'Недоступна' }}</strong><small>выбранная схема</small></article>
        <article class="metric-card"><span>Размер схемы</span><strong>{{ formatBytes(totalBytes) }}</strong><small>данные и индексы сейчас</small></article>
        <article class="metric-card"><span>Чистый рост</span><strong>{{ growthText }}</strong><small>сравнение измерений минимум за 23 часа</small></article>
        <article class="metric-card"><span>Свободно на /srv/ai</span><strong>{{ formatBytes(report?.data.disk_free_bytes ?? null) }}</strong><small>обязательный резерв {{ formatBytes(report?.data.disk_reserve_bytes ?? null) }}</small></article>
        <article class="metric-card"><span>До резерва диска</span><strong>{{ reserveForecast }}</strong><small>{{ reserveForecastNote }}</small></article>
      </div>

      <div class="alert alert-info estimate-note">
        <Database :size="17" /><span>{{ report?.data.row_estimate_note || 'Количество строк InnoDB — оценка из information_schema; содержимое запросов и данных не читается.' }}</span>
      </div>

      <section class="surface storage-section">
        <div class="section-heading compact-heading">
          <div><h2>Размер таблиц</h2><p>{{ report?.data.totals?.table_count ?? 0 }} таблиц · около {{ number(report?.data.totals?.estimated_rows) }} строк</p></div>
          <span class="updated-note">Снимок роста: {{ report?.data.sample?.sampled_at ? formatDate(report.data.sample.sampled_at) : 'ожидается первый интервал' }}</span>
        </div>
        <div v-if="!report?.data.tables.length" class="empty-state">Метаинформация таблиц пока недоступна.</div>
        <div v-else class="table-scroll">
          <table class="data-table">
            <thead><tr><th>Таблица</th><th>Строки, оценка</th><th>Данные</th><th>Индексы</th><th>Всего</th></tr></thead>
            <tbody><tr v-for="table in report.data.tables" :key="table.name">
              <td class="table-name">{{ table.name }}</td><td>{{ number(table.estimated_rows) }}</td>
              <td>{{ formatBytes(table.data_bytes) }}</td><td>{{ formatBytes(table.index_bytes) }}</td><td><strong>{{ formatBytes(table.total_bytes) }}</strong></td>
            </tr></tbody>
          </table>
        </div>
      </section>

      <section class="storage-section">
        <div class="section-heading compact-heading"><div><h2>История размера MariaDB</h2><p>Снимки раз в 15 минут; отсутствующие периоды не интерполируются.</p></div></div>
        <div class="database-chart"><TelemetryLineChart title="Размер схемы" subtitle="Размер данных и индексов" unit="ГиБ" :series="sizeSeries" :expected-interval-seconds="900" /></div>
      </section>

      <section class="surface storage-section retention-section">
        <div class="section-heading compact-heading"><div><h2>Политика хранения</h2><p>Изменения применятся при следующем запуске ограниченной пакетной очистки.</p></div></div>
        <form class="retention-grid" @submit.prevent="saveRetention">
          <label class="retention-field"><span>Исходные системные измерения, дней</span><input v-model.number="draft.raw_days" type="number" min="7" max="30" required><small>Минимум 7 дней</small></label>
          <label class="retention-field"><span>Измерения моделей, дней</span><input v-model.number="draft.model_sample_days" type="number" min="7" max="30" required><small>Минимум 7 дней</small></label>
          <label class="retention-field"><span>Жизненный цикл GPU-процессов, дней</span><input v-model.number="draft.process_days" type="number" min="90" max="3650" required></label>
          <label class="retention-field"><span>События моделей, дней</span><input v-model.number="draft.model_event_days" type="number" min="90" max="3650" required></label>
          <label class="retention-field"><span>Метаданные журналов, дней</span><input v-model.number="draft.journal_days" type="number" min="90" max="3650" required></label>
          <label class="retention-field"><span>История запросов LLM, дней</span><input v-model.number="draft.request_days" type="number" min="90" max="3650" required><small>По умолчанию 365 дней</small></label>
          <label class="retention-field"><span>Восстановленные инциденты, дней</span><input v-model.number="draft.incident_days" type="number" min="90" max="3650" required></label>
          <label class="retention-field"><span>История размера базы, дней</span><input v-model.number="draft.storage_sample_days" type="number" min="365" max="3650" required><small>Минимум 1 год</small></label>
          <label class="retention-field"><span>Минутные агрегаты, дней</span><input v-model.number="draft.rollup_days['60']" type="number" min="30" max="365" required></label>
          <label class="retention-field"><span>15-минутные агрегаты, дней</span><input v-model.number="draft.rollup_days['900']" type="number" min="90" max="1095" required></label>
          <label class="retention-field"><span>Часовые агрегаты, дней</span><input v-model.number="draft.rollup_days['3600']" type="number" min="365" max="3650" required></label>
          <label class="retention-field"><span>Суточные агрегаты, дней</span><input v-model.number="draft.rollup_days['86400']" type="number" min="365" max="3650" required></label>
          <div class="retention-footer">
            <p><ShieldCheck :size="16" /> Жёсткий резерв диска 30 GiB нельзя уменьшить. Обновления не удаляют модели, файлы или данные других сервисов.</p>
            <span v-if="saveMessage" class="save-message" role="status">{{ saveMessage }}</span>
            <button class="button button-primary" type="submit" :disabled="saving || !isAdmin"><Save :size="16" />{{ saving ? 'Сохраняю…' : 'Сохранить сроки' }}</button>
          </div>
        </form>
      </section>
    </template>
  </section>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, reactive, ref } from 'vue';
import { Database, RefreshCw, Save, ShieldAlert, ShieldCheck, TriangleAlert } from 'lucide-vue-next';
import api, { type DatabaseRetentionPolicy, type DatabaseStorageReport } from '@/api/api';
import { formatDateTime } from '@/utils/timezone.mjs';
import TelemetryLineChart from '@/components/TelemetryLineChart.vue';
import type { TelemetryChartSeries } from '@/components/TelemetryLineChart.vue';

const report = ref<{ availability: string; reason?: string; data: DatabaseStorageReport } | null>(null);
const isAdmin = ref(false);
const loading = ref(false);
const saving = ref(false);
const errorMessage = ref('');
const saveMessage = ref('');
let pollTimer: ReturnType<typeof setInterval> | undefined;
const draft = reactive<DatabaseRetentionPolicy>({
  raw_days: 7, model_sample_days: 7, process_days: 365, model_event_days: 365,
  journal_days: 365, request_days: 365, incident_days: 365, storage_sample_days: 400,
  rollup_days: { '60': 90, '900': 365, '3600': 1825, '86400': 3650 },
});

const totalBytes = computed(() => {
  const totals = report.value?.data.totals;
  return totals ? totals.data_bytes + totals.index_bytes : null;
});
const growthText = computed(() => {
  const rate = report.value?.data.growth_bytes_per_day;
  return rate == null ? 'Нужно ≥ 24 ч' : `${rate >= 0 ? '+' : '−'}${formatBytes(Math.abs(rate))}/сутки`;
});
const reserveForecast = computed(() => report.value?.data.days_until_reserve == null ? 'Пока нет оценки' : `${number(report.value.data.days_until_reserve)} дн.`);
const reserveForecastNote = computed(() => {
  const data = report.value?.data;
  if (data?.disk_consumption_bytes_per_day == null) return 'Нет подтверждённого снижения свободного места за ≥ 23 ч';
  const period = data.disk_forecast_from && data.disk_forecast_to
    ? ` · ${formatDate(data.disk_forecast_from)} — ${formatDate(data.disk_forecast_to)}`
    : '';
  return `Фактический спад ${formatBytes(data.disk_consumption_bytes_per_day)}/сутки${period}`;
});
const sizeSeries = computed<TelemetryChartSeries[]>(() => [{
  name: 'MariaDB', color: '#596be3', values: (report.value?.data.history ?? []).map(point => [point.sampled_at, point.total_bytes / (1024 ** 3)] as [string, number | null]),
}]);

function number(value: number | string | null | undefined): string { return value == null ? 'Недоступно' : Number(value).toLocaleString('ru-RU', { maximumFractionDigits: 1 }); }
function formatBytes(value: number | null): string {
  if (value == null) return 'Недоступно';
  if (value === 0) return '0 Б';
  const units = ['Б', 'КиБ', 'МиБ', 'ГиБ', 'ТиБ']; let amount = Math.abs(value); let index = 0;
  while (amount >= 1024 && index < units.length - 1) { amount /= 1024; index++; }
  const sign = value < 0 ? '−' : '';
  return `${sign}${amount.toLocaleString('ru-RU', { maximumFractionDigits: index > 1 ? 2 : 0 })} ${units[index]}`;
}
function formatDate(value: string): string { return formatDateTime(value); }
function copyPolicy(policy: DatabaseRetentionPolicy): void {
  Object.assign(draft, { ...policy, rollup_days: { ...policy.rollup_days } });
}
async function load(copyRetention: boolean): Promise<void> {
  loading.value = true;
  try {
    const user = await api.auth.me();
    isAdmin.value = user.data.role === 'admin';
    if (!isAdmin.value) { errorMessage.value = ''; return; }
    const response = await api.telemetry.databaseStorage();
    report.value = response.data;
    if (copyRetention) copyPolicy(response.data.data.retention);
    errorMessage.value = '';
  } catch (error) {
    console.error('Ошибка чтения хранилища MariaDB:', error);
    errorMessage.value = 'Не удалось получить сведения о базе данных. Проверьте авторизацию и состояние API.';
  } finally { loading.value = false; }
}
async function saveRetention(): Promise<void> {
  saving.value = true; saveMessage.value = ''; errorMessage.value = '';
  try {
    const response = await api.telemetry.updateRetentionPolicy({ ...draft, rollup_days: { ...draft.rollup_days } });
    copyPolicy(response.data.data);
    saveMessage.value = 'Политика сохранена.';
    await load(false);
  } catch (error) {
    console.error('Ошибка сохранения сроков хранения:', error);
    errorMessage.value = 'Сроки не сохранены. Проверьте диапазоны и права администратора.';
  } finally { saving.value = false; }
}
onMounted(() => { void load(true); pollTimer = setInterval(() => { void load(false); }, 60_000); });
onUnmounted(() => { if (pollTimer) clearInterval(pollTimer); });
</script>

<style scoped>
.refresh-button { display: inline-flex; align-items: center; gap: 8px; flex: 0 0 auto; }
.metric-grid { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 12px; margin: 18px 0; }
.metric-card { min-width: 0; padding: 17px; border: 1px solid var(--border, #e5e9f0); border-radius: 14px; background: var(--surface, #fff); display: grid; gap: 7px; }
.metric-card > span, .metric-card small { color: var(--muted, #748096); font-size: 12px; }
.metric-card strong { min-width: 0; font-size: clamp(17px, 2vw, 23px); overflow-wrap: anywhere; }
.estimate-note { align-items: flex-start; }
.storage-section { margin-top: 20px; padding: 18px; }
.compact-heading { margin: 0 0 14px; align-items: flex-start; }
.compact-heading h2 { margin: 0 0 4px; font-size: 18px; }
.compact-heading p { margin: 0; color: var(--muted, #748096); font-size: 13px; }
.table-scroll { overflow-x: auto; }
.data-table { width: 100%; border-collapse: collapse; min-width: 620px; text-align: left; }
.data-table th, .data-table td { border-bottom: 1px solid var(--border, #e5e9f0); padding: 10px 12px; white-space: nowrap; }
.data-table th { color: var(--muted, #748096); font-size: 12px; font-weight: 600; }
.data-table td { font-size: 13px; }
.table-name { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; }
.empty-state { padding: 22px 4px; color: var(--muted, #748096); }
.database-chart { min-width: 0; }
.retention-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 14px; }
.retention-field { min-width: 0; display: grid; gap: 6px; }
.retention-field > span { font-size: 13px; font-weight: 600; }
.retention-field input { width: 100%; min-height: 40px; padding: 8px 10px; border: 1px solid var(--border, #dce2eb); border-radius: 9px; color: var(--ink, #172033); background: var(--surface, #fff); }
.retention-field small { color: var(--muted, #748096); font-size: 11px; }
.retention-footer { display: flex; align-items: center; justify-content: space-between; gap: 12px; grid-column: 1 / -1; flex-wrap: wrap; padding-top: 8px; border-top: 1px solid var(--border, #e5e9f0); }
.retention-footer p { display: flex; align-items: flex-start; gap: 8px; flex: 1 1 320px; margin: 0; color: var(--muted, #748096); font-size: 12px; }
.retention-footer p svg { flex: 0 0 auto; color: #248b69; }
.save-message { color: #18764f; font-size: 13px; }
.spinning { animation: spin 1s linear infinite; }
@keyframes spin { to { transform: rotate(360deg); } }
@media (max-width: 900px) { .metric-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } .retention-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 520px) { .metric-grid, .retention-grid { grid-template-columns: 1fr; } .storage-section { padding: 14px; } .retention-footer { align-items: stretch; } .retention-footer .button { width: 100%; justify-content: center; } .refresh-button { padding: 9px; font-size: 0; } .refresh-button svg { width: 18px; height: 18px; } }
</style>
