<template>
  <section class="page-view">
    <header class="page-heading">
      <div class="page-heading-copy">
        <p class="eyebrow">Инциденты и правила</p>
        <h1 class="page-title">Оповещения</h1>
        <p class="page-description">Панель отслеживает отклонения по сохранённой телеметрии и новые нормализованные события.</p>
      </div>
      <div class="page-actions">
        <span class="updated-note">{{ generatedAt ? `Обновлено ${formatTime(generatedAt)}` : 'Загрузка…' }}</span>
        <button class="button button-secondary" :disabled="loading" @click="load"><RefreshCw :size="15" :class="{ spinning: loading }" /> Обновить</button>
      </div>
    </header>

    <div class="alert alert-info"><ShieldCheck :size="17" /><span>Режим только для наблюдения: оповещения не меняют частоты, питание, службы и процессы. Жёсткий дисковый резерв 30 GiB нельзя отключить. Для редактирования правил нужны права администратора.</span></div>
    <div v-if="errorMessage" class="alert alert-error" role="alert"><TriangleAlert :size="17" />{{ errorMessage }}</div>
    <div v-if="successMessage" class="alert alert-success" role="status"><Check :size="17" />{{ successMessage }}</div>

    <div class="metric-grid alerts-summary">
      <article class="metric-card"><div class="metric-top"><span class="metric-label">Активные инциденты</span><span class="metric-icon"><BellRing :size="17" /></span></div><div class="metric-value">{{ activeCount }}</div><div class="metric-subtitle">Пока не восстановились</div></article>
      <article class="metric-card"><div class="metric-top"><span class="metric-label">Правила включены</span><span class="metric-icon"><ListChecks :size="17" /></span></div><div class="metric-value">{{ enabledCount }}<small> / {{ supportedCount }}</small></div><div class="metric-subtitle">Доступные источники телеметрии</div></article>
      <article class="metric-card"><div class="metric-top"><span class="metric-label">Последняя запись</span><span class="metric-icon"><Database :size="17" /></span></div><div class="metric-value metric-value-compact">{{ lastSuccessText }}</div><div class="metric-subtitle">Сбор данных: {{ collectorStatusLabel }}</div></article>
    </div>

    <div class="section-heading"><div><h2>Текущие и недавние инциденты</h2><p>Подтверждение просмотра не закрывает инцидент. Восстановление фиксируется отдельно.</p></div></div>
    <div v-if="loading && incidents.length === 0" class="surface loading-state"><div><div class="spinner" /><span>Загружаю инциденты…</span></div></div>
    <div v-else-if="incidents.length" class="incident-list">
      <article v-for="incident in incidents" :key="incident.id" class="surface incident-card" :class="`incident-${incident.status}`">
        <div class="incident-indicator" :class="`severity-${incident.severity}`"><span class="severity-dot" />{{ severityLabel(incident.severity) }}</div>
        <div class="incident-main">
          <div class="incident-title-row"><strong>{{ incident.rule_name }}</strong><span class="incident-state" :class="`state-${incident.status}`">{{ incident.status === 'active' ? 'Активен' : 'Восстановлен' }}</span></div>
          <p>{{ entityLabel(incident.entity_key, incident.source_state) }} · {{ valueLabel(incident) }}</p>
          <small>Начало: {{ dateText(incident.first_seen_at) }} · Последнее наблюдение: {{ dateText(incident.last_seen_at) }}<template v-if="incident.recovered_at"> · Восстановлен: {{ dateText(incident.recovered_at) }}</template></small>
          <small v-if="incident.acknowledged_at" class="ack-copy">Просмотр отмечен {{ incident.acknowledged_by_name || 'администратором' }} · {{ dateText(incident.acknowledged_at) }}<template v-if="incident.acknowledgement_comment"> · {{ incident.acknowledgement_comment }}</template></small>
        </div>
        <button v-if="isAdmin && !incident.acknowledged_at" class="button button-secondary incident-ack" :disabled="savingId === incident.id" @click="acknowledge(incident.id)"><Check :size="14" /> Отметить просмотр</button>
      </article>
    </div>
    <div v-else class="surface empty-state"><CircleCheck :size="22" /><div><strong>Активных инцидентов нет</strong><p>Оповещения появятся после устойчивого нарушения порога или нового события.</p></div></div>

    <div class="section-heading"><div><h2>Правила мониторинга</h2><p>Пороговые значения редактируются администратором и применяются к реальным свежим измерениям.</p></div></div>
    <div class="rule-list">
      <article v-for="rule in rules" :key="rule.key" class="surface rule-card">
        <div class="rule-head">
          <div class="rule-title"><strong>{{ rule.name }}</strong><span class="rule-state" :class="rule.supported ? (rule.enabled ? 'rule-enabled' : 'rule-disabled') : 'rule-unsupported'">{{ !rule.supported ? 'Источник недоступен' : rule.enabled ? 'Включено' : 'Выключено' }}</span></div>
          <label v-if="isAdmin && rule.supported" class="toggle-control"><input v-model="drafts[rule.key].enabled" type="checkbox" /><span>Включено</span></label>
        </div>
        <p class="rule-description">{{ rule.description }}</p>
        <div v-if="rule.supported" class="rule-thresholds">
          <label v-if="rule.warning_threshold !== null">Предупреждение <span><input v-model.number="drafts[rule.key].warning" type="number" step="any" :aria-label="`Порог предупреждения: ${rule.name}`" /><small>{{ displayUnit(rule.metric_key) }}</small></span></label>
          <label v-if="rule.critical_threshold !== null">Критический порог <span><input v-model.number="drafts[rule.key].critical" type="number" step="any" :aria-label="`Критический порог: ${rule.name}`" /><small>{{ displayUnit(rule.metric_key) }}</small></span></label>
          <label v-if="rule.comparator !== 'event'">Удержание <span><input v-model.number="drafts[rule.key].hold" type="number" min="15" max="3600" step="15" :aria-label="`Удержание: ${rule.name}`" /><small>сек</small></span></label>
          <label>Восстановление <span><input v-model.number="drafts[rule.key].recovery" type="number" min="15" max="3600" step="15" :aria-label="`Восстановление: ${rule.name}`" /><small>сек</small></span></label>
        </div>
        <p v-else class="unsupported-reason"><TriangleAlert :size="14" />{{ rule.unsupported_reason }}</p>
        <div v-if="isAdmin && rule.supported" class="rule-actions"><button class="button button-secondary" :disabled="savingKey === rule.key" @click="saveRule(rule)"><Save :size="14" />{{ savingKey === rule.key ? 'Сохранение…' : 'Сохранить правило' }}</button></div>
        <p v-if="rule.key === 'ai_disk_free'" class="rule-safety-note">Критический порог защищён и не может быть ниже 30 GiB.</p>
      </article>
    </div>
  </section>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { BellRing, Check, CircleCheck, Database, ListChecks, RefreshCw, Save, ShieldCheck, TriangleAlert } from 'lucide-vue-next';
import api from '@/api/api';
import { formatDateTime, formatTime } from '@/utils/timezone.mjs';
import type { AlertIncident, AlertRule } from '@/api/api';

type Draft = { warning: number | null; critical: number | null; hold: number; recovery: number; enabled: boolean };
const rules = ref<AlertRule[]>([]);
const incidents = ref<AlertIncident[]>([]);
const drafts = reactive<Record<string, Draft>>({});
const activeCount = ref(0);
const collectorStatus = ref('');
const lastSuccessAt = ref<string | null>(null);
const generatedAt = ref<Date | null>(null);
const isAdmin = ref(false);
const loading = ref(false);
const errorMessage = ref('');
const successMessage = ref('');
const savingKey = ref('');
const savingId = ref<number | null>(null);
let pollTimer: number | undefined;
const supportedCount = computed(() => rules.value.filter((rule) => rule.supported).length);
const enabledCount = computed(() => rules.value.filter((rule) => rule.supported && rule.enabled).length);
const lastSuccessText = computed(() => lastSuccessAt.value ? formatTime(lastSuccessAt.value, { hour: '2-digit', minute: '2-digit', second: '2-digit' }) : 'Недоступно');
const collectorStatusLabel = computed(() => ({
  healthy: 'Работает', recovering: 'Восстанавливает очередь', degraded: 'Есть ошибки',
  starting: 'Запускается', unavailable: 'Недоступен',
}[collectorStatus.value] ?? 'Нет сведений'));

async function load(): Promise<void> {
  loading.value = true;
  try {
    const [alertsResponse, userResponse] = await Promise.all([api.telemetry.alerts(), api.auth.me()]);
    const payload = alertsResponse.data;
    rules.value = payload.data.rules;
    incidents.value = payload.data.incidents;
    activeCount.value = payload.meta.active_count;
    collectorStatus.value = payload.meta.collector_status || 'нет сведений';
    lastSuccessAt.value = payload.meta.last_success_at;
    generatedAt.value = new Date(payload.meta.generated_at);
    isAdmin.value = userResponse.data.role === 'admin';
    for (const rule of rules.value) {
      const divisor = byteMetric(rule.metric_key) ? 1024 ** 3 : 1;
      drafts[rule.key] = {
        warning: rule.warning_threshold === null ? null : rule.warning_threshold / divisor,
        critical: rule.critical_threshold === null ? null : rule.critical_threshold / divisor,
        hold: rule.hold_seconds, recovery: rule.recovery_seconds, enabled: rule.enabled,
      };
    }
    errorMessage.value = '';
  } catch (error) {
    console.error('Ошибка загрузки оповещений:', error);
    errorMessage.value = 'Не удалось прочитать правила и инциденты. Проверьте авторизацию и состояние API.';
  } finally { loading.value = false; }
}
async function saveRule(rule: AlertRule): Promise<void> {
  const draft = drafts[rule.key];
  if (!draft) return;
  savingKey.value = rule.key; errorMessage.value = ''; successMessage.value = '';
  const divisor = byteMetric(rule.metric_key) ? 1024 ** 3 : 1;
  try {
    await api.telemetry.updateAlertRule(rule.key, {
      warning_threshold: draft.warning === null ? null : draft.warning * divisor,
      critical_threshold: draft.critical === null ? null : draft.critical * divisor,
      ...(rule.comparator === 'event' ? {} : { hold_seconds: draft.hold }),
      recovery_seconds: draft.recovery, enabled: draft.enabled,
    });
    successMessage.value = `Правило «${rule.name}» сохранено.`;
    await load();
  } catch (error) {
    console.error('Ошибка сохранения правила оповещения:', error);
    errorMessage.value = 'Правило не сохранено. Проверьте диапазон порогов и права администратора.';
  } finally { savingKey.value = ''; }
}
async function acknowledge(id: number): Promise<void> {
  savingId.value = id; errorMessage.value = ''; successMessage.value = '';
  try {
    await api.telemetry.acknowledgeAlert(id);
    successMessage.value = 'Просмотр отмечен. Активный инцидент останется открыт до восстановления показателя.';
    await load();
  } catch (error) {
    console.error('Ошибка подтверждения просмотра инцидента:', error);
    errorMessage.value = 'Не удалось отметить просмотр инцидента.';
  } finally { savingId.value = null; }
}
function byteMetric(metric: string): boolean { return ['gpu_vram_free_bytes', 'memory_available_bytes', 'ai_disk_free_bytes'].includes(metric); }
function displayUnit(metric: string): string {
  if (byteMetric(metric)) return 'GiB';
  if (metric.includes('temperature')) return '°C';
  if (metric.includes('percent')) return '%';
  if (metric.includes('seconds')) return 'сек';
  if (metric.endsWith('_ms')) return 'мс';
  if (metric === 'llm_error_count_5m') return 'ошибок / 5 мин';
  return '';
}
function valueLabel(incident: AlertIncident): string {
  if (incident.metric_key === 'kernel_event') return incident.source_state ? `Событие: ${incident.source_state}` : 'Событие ядра';
  if (incident.metric_key === 'service_active_state') return `Состояние: ${incident.source_state || 'неизвестно'}`;
  if (incident.metric_key === 'model_status') return `Статус: ${incident.source_state || 'ошибка'}`;
  if (incident.metric_key === 'gpu_presence') return `GPU ${incident.source_state || ''} отсутствует в свежем снимке`;
  if (incident.observed_value === null) return incident.source_state || 'Значение недоступно';
  const value = byteMetric(incident.metric_key) ? `${(incident.observed_value / 1024 ** 3).toFixed(2)} GiB` : incident.metric_key.includes('temperature') ? `${incident.observed_value.toFixed(1)} °C` : incident.metric_key.includes('percent') ? `${incident.observed_value.toFixed(1)}%` : incident.metric_key.endsWith('_ms') ? `${Math.round(incident.observed_value).toLocaleString('ru-RU')} мс` : incident.metric_key === 'llm_error_count_5m' ? `${Math.round(incident.observed_value).toLocaleString('ru-RU')} ошибок / 5 мин` : String(incident.observed_value);
  const threshold = incident.threshold_value === null ? null : byteMetric(incident.metric_key) ? `${(incident.threshold_value / 1024 ** 3).toFixed(2)} GiB` : incident.metric_key.endsWith('_ms') ? `${Math.round(incident.threshold_value).toLocaleString('ru-RU')} мс` : incident.metric_key === 'llm_error_count_5m' ? `${Math.round(incident.threshold_value).toLocaleString('ru-RU')} ошибок / 5 мин` : String(incident.threshold_value);
  return threshold === null ? value : `${value} · порог ${threshold}`;
}
function entityLabel(entity: string, state: string | null): string {
  if (entity.startsWith('gpu:')) return `GPU ${state ?? entity.slice(4, 17)}`;
  if (entity.startsWith('service:')) return `Служба ${entity.slice(8)}`;
  if (entity.startsWith('model:')) return `Модель ${entity.slice(6)}`;
  if (entity.startsWith('request:')) return `Запрос ${entity.slice(8, 20)}`;
  return entity === 'server' ? 'Сервер' : entity === 'collector' ? 'Сборщик телеметрии' : entity;
}
function severityLabel(value: string): string { return ({ critical: 'Критическое', warning: 'Предупреждение', info: 'Информация' } as Record<string, string>)[value] || value; }
function dateText(value: string): string { const date = new Date(value); return Number.isNaN(date.getTime()) ? 'Недоступно' : formatDateTime(date, { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit', second: '2-digit' }); }
function hasUnsavedChanges(): boolean {
  return rules.value.some((rule) => {
    const draft = drafts[rule.key];
    const divisor = byteMetric(rule.metric_key) ? 1024 ** 3 : 1;
    return draft && (draft.enabled !== rule.enabled || draft.hold !== rule.hold_seconds || draft.recovery !== rule.recovery_seconds
      || (draft.warning === null ? null : draft.warning * divisor) !== rule.warning_threshold
      || (draft.critical === null ? null : draft.critical * divisor) !== rule.critical_threshold);
  });
}
onMounted(() => { void load(); pollTimer = window.setInterval(() => { if (!document.hidden && !savingKey.value && !savingId.value && !hasUnsavedChanges()) void load(); }, 30_000); });
onBeforeUnmount(() => { if (pollTimer !== undefined) window.clearInterval(pollTimer); });
</script>

<style scoped>
.alerts-summary { margin-bottom: 8px; }
.metric-value small { color: var(--muted); font-size: 13px; font-weight: 600; }
.section-heading { align-items: flex-end; margin-top: 30px; }
.incident-list,.rule-list { display: grid; gap: 10px; }
.incident-card { display: grid; grid-template-columns: 150px minmax(0,1fr) auto; align-items: start; gap: 16px; padding: 16px; }
.incident-recovered { opacity: .8; }
.incident-indicator { display: inline-flex; align-items: center; gap: 8px; padding-top: 2px; font-size: 11px; font-weight: 700; }
.severity-dot { width: 9px; height: 9px; border-radius: 50%; background: currentColor; }
.severity-warning { color: var(--warning); } .severity-critical { color: var(--danger); } .severity-info { color: var(--muted); }
.incident-main { min-width: 0; }
.incident-title-row { display: flex; flex-wrap: wrap; align-items: center; gap: 9px; }
.incident-title-row strong { color: var(--ink); font-size: 13px; }
.incident-state,.rule-state { display: inline-flex; align-items: center; border-radius: 99px; padding: 4px 8px; font-size: 10px; font-weight: 700; }
.state-active,.rule-enabled { color: #a33720; background: #fff1ec; } .state-recovered,.rule-disabled { color: #17613a; background: #effaf3; } .rule-unsupported { color: #6b7280; background: #f0f2f5; }
.incident-main p { margin: 6px 0; color: var(--muted); font-size: 11px; }
.incident-main small { display: block; color: var(--muted); font-size: 10px; line-height: 1.6; overflow-wrap: anywhere; }
.ack-copy { color: var(--success) !important; }
.incident-ack { white-space: nowrap; }
.empty-state { display: flex; align-items: center; gap: 14px; padding: 22px; color: var(--success); }
.empty-state strong { color: var(--ink); font-size: 13px; }
.empty-state p { margin: 5px 0 0; color: var(--muted); font-size: 11px; }
.rule-card { padding: 17px; }
.rule-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; }
.rule-title { display: flex; align-items: center; flex-wrap: wrap; gap: 10px; }
.rule-title strong { color: var(--ink); font-size: 13px; }
.rule-description { margin: 7px 0 13px; color: var(--muted, #606c7f); font-size: 11px; line-height: 1.5; }
.toggle-control { display: inline-flex; align-items: center; gap: 7px; color: var(--muted); font-size: 10px; }
.toggle-control input { accent-color: #5148dc; }
.rule-thresholds { display: grid; grid-template-columns: repeat(4,minmax(120px,1fr)); gap: 10px; }
.rule-thresholds label { display: grid; gap: 5px; color: var(--muted); font-size: 10px; }
.rule-thresholds label span { display: flex; align-items: center; gap: 6px; }
.rule-thresholds input { width: 100%; min-width: 0; min-height: 34px; padding: 0 8px; border: 1px solid var(--line); border-radius: 8px; color: var(--ink); background: var(--surface); font-size: 11px; }
.rule-thresholds small { color: var(--muted); white-space: nowrap; }
.rule-actions { display: flex; justify-content: flex-end; margin-top: 12px; }
.unsupported-reason,.rule-safety-note { display: flex; align-items: flex-start; gap: 6px; margin: 9px 0 0; color: var(--warning); font-size: 10px; line-height: 1.5; }
.rule-safety-note { color: var(--success); }
@media (max-width: 900px) { .rule-thresholds { grid-template-columns: repeat(2,minmax(120px,1fr)); } }
@media (max-width: 700px) { .incident-card { grid-template-columns: 1fr; gap: 9px; } .incident-ack { justify-self: start; } }
@media (max-width: 480px) { .alerts-summary { grid-template-columns: 1fr; } .rule-head { align-items: flex-start; flex-direction: column; } .rule-thresholds { grid-template-columns: 1fr 1fr; } .page-heading { align-items: flex-start; flex-direction: column; } .page-actions { width: 100%; justify-content: space-between; } }
</style>
