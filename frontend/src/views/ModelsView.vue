<template>
  <section class="page-view">
    <header class="page-heading">
      <div class="page-heading-copy">
        <p class="eyebrow">Искусственный интеллект</p>
        <h1 class="page-title">Модели</h1>
        <p class="page-description">Каталог моделей маршрутизатора llama.cpp. Готовность подтверждается его состоянием; модели ради мониторинга не запускаются.</p>
      </div>
      <div class="page-actions">
        <span class="updated-note">{{ updatedAt ? `Снимок ${formatTime(updatedAt)}` : '' }}</span>
        <RouterLink class="button button-secondary" to="/models/compare">Сравнить модели</RouterLink>
        <button class="button button-secondary" :disabled="busy" @click="refresh"><RefreshCw :size="15" :class="{ spinning: busy }" /> Обновить</button>
      </div>
    </header>

    <div v-if="errorMessage" class="alert alert-error" role="alert"><TriangleAlert :size="17" />{{ errorMessage }}</div>
    <div v-if="loading" class="surface loading-state"><div><div class="spinner" /><span>Читаю каталог маршрутизатора…</span></div></div>
    <template v-else-if="models.length">
      <div class="model-summary metric-grid">
        <article class="metric-card"><span class="metric-label">В каталоге</span><div class="metric-value">{{ models.length }}</div><div class="metric-subtitle">обнаруженные конфигурации</div></article>
        <article class="metric-card"><span class="metric-label">Загружено</span><div class="metric-value">{{ countStatus('loaded') }}</div><div class="metric-subtitle">подтверждено состоянием маршрутизатора</div></article>
        <article class="metric-card"><span class="metric-label">Обрабатывают запрос</span><div class="metric-value">{{ sum('requests_processing') }}</div><div class="metric-subtitle">по текущим метрикам сервера</div></article>
        <article class="metric-card"><span class="metric-label">Ожидают</span><div class="metric-value">{{ sum('requests_deferred') }}</div><div class="metric-subtitle">отложенные запросы маршрутизатора</div></article>
      </div>
      <p class="model-counter-note">Счётчики токенов — накопительные значения llama.cpp с момента запуска процесса. После перезапуска они могут обнулиться; скорость и историю запросов панель пока не выводит.</p>
      <div class="model-grid">
        <article v-for="model in models" :key="model.model_id" class="surface model-card">
          <header class="model-card-heading">
            <div class="model-title-wrap"><h2>{{ model.display_name }}</h2><code>{{ model.model_id }}</code></div>
            <span class="model-status" :class="`model-status-${state(model)}`"><span class="status-dot" />{{ statusLabel(model) }}</span>
          </header>
          <p class="model-stale" :class="{ 'model-is-stale': isStale(model) }">
            {{ model.sampled_at ? `Состояние измерено ${formatDate(model.sampled_at)}` : 'Нет снимка состояния' }}
            <template v-if="isStale(model)"> · источник давно не обновлялся</template>
          </p>
          <div class="model-stat-grid">
            <div><span>Настроенный контекст</span><strong>{{ tokens(model.context_configured) }}</strong></div>
            <div><span>Заявленный контекст модели</span><strong>{{ tokens(model.native_context) }}</strong></div>
            <div><span>Контекст слота</span><strong>{{ tokens(model.context_per_slot) }}</strong></div>
            <div><span>Параллельные слоты</span><strong>{{ value(model.parallel_slots) }}</strong></div>
            <div><span>Активные слоты</span><strong>{{ value(model.active_slots) }}</strong></div>
            <div><span>Входные токены</span><strong>{{ value(model.prompt_tokens_total) }}</strong></div>
            <div><span>Из кэша</span><strong>{{ cacheSummary(model) }}</strong></div>
            <div><span>Выходные токены</span><strong>{{ value(model.decode_tokens_total) }}</strong></div>
            <div><span>Batch / Ubatch</span><strong>{{ value(model.batch_size) }} / {{ value(model.ubatch_size) }}</strong></div>
          </div>
          <details class="model-config">
            <summary>Параметры запуска и распределение</summary>
            <dl>
              <div><dt>Файл модели</dt><dd class="model-path">{{ model.model_path || 'Источник не сообщил путь' }}</dd></div>
              <div><dt>Устройства</dt><dd>{{ deviceList(model) }}</dd></div>
              <div><dt>Tensor split</dt><dd>{{ splitList(model) }}</dd></div>
              <div><dt>Максимальный вывод</dt><dd>{{ tokens(model.max_output_configured) }}</dd></div>
              <div><dt>Контекст в каталоге маршрутизатора</dt><dd>{{ tokens(model.context_length_catalog) }}</dd></div>
              <div><dt>Квантование GGUF</dt><dd>{{ model.quantization || 'Недоступно в каталоге' }}</dd></div>
              <div><dt>Архитектура</dt><dd>{{ model.catalog_metadata.model_architecture || 'Источник не сообщает' }}</dd></div>
              <div><dt>Параметры модели</dt><dd>{{ countValue(model.parameter_count) }}</dd></div>
              <div><dt>Размер из GGUF metadata</dt><dd>{{ byteSize(model.model_size_bytes) }}</dd></div>
              <div><dt>VRAM этой модели</dt><dd>Недоступно: GPU-снимки не связывают память с ID модели</dd></div>
              <div><dt>Модальности</dt><dd>{{ modalitySummary(model.catalog_metadata) }}</dd></div>
              <div><dt>Источник метаданных</dt><dd>{{ model.catalog_metadata.metadata_source || 'Источник не сообщает GGUF meta' }}</dd></div>
              <div><dt>KV-cache K / V</dt><dd>{{ model.configuration.cache_type_k || '—' }} / {{ model.configuration.cache_type_v || '—' }}</dd></div>
              <div><dt>Режим рассуждения</dt><dd>{{ model.configuration.reasoning_effort || 'не указан' }} · бюджет {{ value(model.configuration.reasoning_budget) }}</dd></div>
            </dl>
          </details>
          <RouterLink class="model-detail-link" :to="`/models/${encodeURIComponent(model.model_id)}`">История и аналитика модели <span aria-hidden="true">→</span></RouterLink>
        </article>
      </div>
    </template>
    <div v-else class="surface loading-state">Источник модели недоступен или вернул пустой каталог. Состояние не подменено демонстрационными данными.</div>
  </section>
</template>

<script setup lang="ts">
import { onMounted, onUnmounted, ref } from 'vue';
import { RouterLink } from 'vue-router';
import { RefreshCw, TriangleAlert } from 'lucide-vue-next';
import api from '@/api/api';
import { formatDateTime, formatTime } from '@/utils/timezone.mjs';
import type { ModelTelemetry } from '@/api/api';

const models = ref<ModelTelemetry[]>([]);
const loading = ref(true);
const busy = ref(false);
const errorMessage = ref('');
const updatedAt = ref<Date | null>(null);
let timer: ReturnType<typeof setInterval> | undefined;

async function refresh(): Promise<void> {
  if (busy.value) return;
  busy.value = true;
  try {
    const response = await api.models.list();
    models.value = response.data.data || [];
    errorMessage.value = '';
    updatedAt.value = new Date();
  } catch {
    errorMessage.value = 'Не удалось прочитать сохранённый каталог моделей. Проверьте collector и доступность маршрутизатора.';
  } finally {
    busy.value = false;
    loading.value = false;
  }
}
function value(value: unknown): string { return value == null || value === '' ? 'Недоступно' : Number(value).toLocaleString('ru-RU'); }
function tokens(value: unknown): string { return value == null ? 'Недоступно' : `${Number(value).toLocaleString('ru-RU')} ток.`; }
function countValue(value: unknown): string { return value == null ? 'Недоступно' : Number(value).toLocaleString('ru-RU'); }
function byteSize(value: unknown): string { return value == null ? 'Недоступно' : `${(Number(value) / 1024 ** 3).toLocaleString('ru-RU', { maximumFractionDigits: 2 })} GiB`; }
function modalitySummary(metadata: Record<string, unknown>): string {
  const input = Array.isArray(metadata.input_modalities) ? metadata.input_modalities.join(', ') : '';
  const output = Array.isArray(metadata.output_modalities) ? metadata.output_modalities.join(', ') : '';
  return input || output ? `вход: ${input || '—'}; выход: ${output || '—'}` : 'Недоступно';
}
function countStatus(status: string): number { return models.value.filter(model => model.status === status && !isStale(model)).length; }
function sum(key: 'requests_processing' | 'requests_deferred'): string {
  const found = models.value.filter(model => model[key] != null && !isStale(model));
  return found.length ? found.reduce((total, model) => total + Number(model[key] || 0), 0).toLocaleString('ru-RU') : '—';
}
function state(model: ModelTelemetry): string { return isStale(model) ? 'unknown' : model.status; }
function statusLabel(model: ModelTelemetry): string {
  if (isStale(model)) return 'Состояние устарело';
  return ({ unloaded: 'Выгружена', queued: 'Ожидает загрузки', loading: 'Загружается', loaded: Number(model.requests_processing || 0) > 0 ? 'Обрабатывает запрос' : 'Загружена', unloading: 'Выгружается', load_error: 'Ошибка загрузки', unknown: 'Неизвестно' } as Record<string, string>)[model.status] || 'Неизвестно';
}
function isStale(model: ModelTelemetry): boolean { return model.sample_age_seconds == null || model.sample_age_seconds > 60; }
function formatDate(value: string): string { return formatDateTime(`${value.replace(' ', 'T')}Z`); }
function cacheSummary(model: ModelTelemetry): string {
  if (model.prompt_tokens_total == null || model.prompt_tokens_cached_total == null) return 'Недоступно';
  const total = Number(model.prompt_tokens_total);
  const cached = Number(model.prompt_tokens_cached_total);
  return `${cached.toLocaleString('ru-RU')} · ${total ? (100 * cached / total).toFixed(1) : '0.0'}%`;
}
function deviceList(model: ModelTelemetry): string { const devices = model.configuration.devices; return Array.isArray(devices) && devices.length ? devices.join(', ') : 'Не указано'; }
function splitList(model: ModelTelemetry): string { const split = model.configuration.tensor_split; return Array.isArray(split) && split.length ? split.join(', ') : 'Не указано'; }

onMounted(() => { void refresh(); timer = setInterval(() => void refresh(), 15_000); });
onUnmounted(() => { if (timer) clearInterval(timer); });
</script>

<style scoped>
.model-counter-note { margin: 0 0 16px; color: var(--muted); font-size: 11px; line-height: 1.5; }
.model-grid { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 14px; }
.model-card { min-width: 0; padding: 18px; }
.model-card-heading { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; }
.model-title-wrap { min-width: 0; }
.model-title-wrap h2 { margin: 0; color: var(--ink); font-size: 15px; line-height: 1.4; overflow-wrap: anywhere; }
.model-title-wrap code { display: inline-block; margin-top: 4px; color: var(--muted); font-size: 10px; overflow-wrap: anywhere; }
.model-status { display: inline-flex; flex: 0 0 auto; align-items: center; gap: 6px; padding: 6px 9px; border-radius: 999px; background: #f0f3f8; color: #536176; font-size: 10px; font-weight: 680; }
.model-status .status-dot { width: 7px; height: 7px; flex-basis: 7px; background: currentColor; }
.model-status-loaded { color: #168253; background: #eaf8f1; }
.model-status-loading,.model-status-queued { color: #a76b0b; background: #fff7e7; }
.model-status-load_error { color: #b42318; background: #fff0ef; }
.model-status-unknown { color: #68758a; background: #f0f3f8; }
.model-stale { margin: 10px 0 14px; color: var(--muted); font-size: 10px; }
.model-is-stale { color: #a76b0b; }
.model-stat-grid { display: grid; grid-template-columns: repeat(4,minmax(0,1fr)); gap: 12px; }
.model-stat-grid > div { min-width: 0; display: grid; gap: 5px; }
.model-stat-grid span { color: var(--muted); font-size: 9px; }
.model-stat-grid strong { color: var(--ink); font-size: 11px; overflow-wrap: anywhere; }
.model-config { margin-top: 16px; border-top: 1px solid var(--line); padding-top: 12px; }
.model-config summary { cursor: pointer; color: var(--primary); font-size: 11px; font-weight: 650; }
.model-config dl { display: grid; gap: 8px; margin: 12px 0 0; }
.model-config dl > div { display: grid; grid-template-columns: minmax(110px, .75fr) 1.25fr; gap: 12px; font-size: 10px; }
.model-config dt { color: var(--muted); }
.model-config dd { margin: 0; color: var(--ink); overflow-wrap: anywhere; }
.model-path { word-break: break-all; }
.model-detail-link { display: flex; justify-content: space-between; margin-top: 15px; padding-top: 12px; border-top: 1px solid var(--line); color: var(--primary); font-size: 11px; font-weight: 650; }
@media (max-width: 900px) { .model-grid { grid-template-columns: minmax(0,1fr); } }
@media (max-width: 600px) { .model-card { padding: 14px; } .model-card-heading { display: grid; } .model-stat-grid { grid-template-columns: repeat(2,minmax(0,1fr)); } }
</style>
