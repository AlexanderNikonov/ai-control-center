<template>
  <section class="page-view">
    <header class="page-heading">
      <div class="page-heading-copy">
        <p class="eyebrow">Производительность моделей</p>
        <h1 class="page-title">Запросы к LLM</h1>
        <p class="page-description">История обращений к маршрутизатору моделей по доступным безопасным метаданным.</p>
      </div>
      <div class="page-actions">
        <button v-if="period === 'live'" class="button button-secondary live-refresh-button" :aria-pressed="autoRefresh" @click="autoRefresh = !autoRefresh">{{ autoRefresh ? 'Live: вкл.' : 'Live: пауза' }}</button>
        <span class="updated-note">{{ updatedAt ? `Обновлено ${formatTime(updatedAt)}` : 'История не загружена' }}</span>
        <button class="button button-secondary" :disabled="loading || !filtersReady" @click="load(page)"><RefreshCw :size="15" :class="{ spinning: loading }" /> Обновить</button>
      </div>
    </header>

    <div class="alert alert-info request-privacy"><ShieldCheck :size="17" /><span>Промпты, ответы, полный заголовок User-Agent, IP-адреса, заголовки авторизации, аргументы инструментов и результаты вызовов не сохраняются. Источник OpenCode/Codex/Open WebUI определяется только по самозаявленному заголовку User-Agent, который можно подделать; остальные обращения остаются неизвестными. Пользователь и конечный IP за SSH-туннелем или NAT не определяются. Счётчики токенов показываются, только если сервер модели передал их в поле usage потокового ответа SSE; отсутствие счётчика не трактуется как ноль. Сквозное время до первого токена на клиенте недоступно. Шлюз измеряет время до первого потокового вывода после получения тела запроса, включая ожидание GPU и подготовку модели, но без сетевой доставки. Отдельное время серверной части начинается после получения GPU-слота.</span></div>
    <div v-if="errorMessage" class="alert alert-error" role="alert"><TriangleAlert :size="17" />{{ errorMessage }}</div>

    <TelemetryPeriodControl v-model="period" :busy="loading || !filtersReady" storage-key="llm_requests_period" @apply="applyPeriod" />

    <div class="request-filters surface">
      <label class="request-id-filter">ID запроса
        <input v-model="requestId" type="search" inputmode="text" placeholder="UUID запроса" autocomplete="off" :disabled="!filtersReady" @keydown.enter="applyFilters" />
      </label>
      <label>Модель
        <select v-model="modelId" :disabled="!filtersReady">
          <option value="">Все модели</option>
          <option v-for="model in models" :key="model.model_id" :value="model.model_id">{{ model.display_name }}</option>
        </select>
      </label>
      <label>Состояние
        <select v-model="status" :disabled="!filtersReady">
          <option value="">Все состояния</option>
          <option value="in_progress">Выполняется</option>
          <option value="completed">Завершён</option>
          <option value="error">Ошибка</option>
          <option value="cancelled">Отменён</option>
        </select>
      </label>
      <label>API
        <select v-model="endpoint" :disabled="!filtersReady">
          <option value="">Все типы</option>
          <option value="chat_completions">Chat Completions</option>
          <option value="responses">Responses</option>
          <option value="completions">Completions</option>
          <option value="embeddings">Embeddings</option>
        </select>
      </label>
      <label>Источник (по User-Agent)
        <select v-model="clientSource" :disabled="!filtersReady">
          <option value="">Все источники</option>
          <option value="opencode">OpenCode · заявлено</option>
          <option value="codex">Codex · заявлено</option>
          <option value="open_webui">Open WebUI · заявлено</option>
          <option value="unknown">Неизвестный клиент</option>
        </select>
      </label>
      <div class="request-filter-actions">
        <button class="button button-primary" :disabled="loading || savingFilters || !filtersReady" @click="applyFilters"><Search :size="15" /> Применить</button>
        <button class="button button-secondary" :disabled="loading || savingFilters || !filtersReady" @click="clearFilters">Сбросить</button>
      </div>
      <p class="request-filter-preference" :class="{ 'request-filter-preference-error': filterPreferenceNotice }" role="status">{{ filterPreferenceNotice || 'Применённые фильтры сохраняются в вашем профиле.' }}</p>
    </div>

    <div v-if="filtersReady && clientSources.length" class="client-source-summary" aria-label="Сводка по источникам запросов">
      <article v-for="source in clientSources" :key="`${source.source}:${source.basis}`" class="surface client-source-card">
        <span>{{ sourceLabel(source.source) }}</span><strong>{{ source.request_count.toLocaleString('ru-RU') }}</strong>
        <small>{{ source.error_count }} ошибок · среднее {{ durationText(source.avg_duration_ms) }}</small>
        <small>Токены: {{ tokenCountText(source.prompt_tokens_total) }} вход. / {{ tokenCountText(source.completion_tokens_total) }} выход.</small>
        <small>{{ requestCountText(source.token_usage_request_count) }} с usage из {{ requestCountText(source.request_count) }}</small>
        <small v-if="source.basis === 'reported_user_agent'">Самозаявленный User-Agent</small>
      </article>
    </div>

    <div v-if="filtersReady" class="request-summary surface">
      <div><span class="eyebrow">Запросы</span><strong>{{ (summary?.request_count ?? total).toLocaleString('ru-RU') }}</strong><small>{{ periodLabel }}</small></div>
      <div><span class="eyebrow">Активны · ошибки</span><strong>{{ (summary?.in_progress_count ?? 0).toLocaleString('ru-RU') }} · {{ (summary?.error_count ?? 0).toLocaleString('ru-RU') }}</strong><small>в выбранном периоде</small></div>
      <div><span class="eyebrow">Среднее до первого вывода</span><strong>{{ durationText(summary?.avg_gateway_first_output_ms ?? null) }}</strong><small>от полного тела на шлюзе; включает очередь и подготовку, исключает сеть клиента · {{ requestCountText(summary?.gateway_first_output_count ?? 0) }}</small></div>
      <div><span class="eyebrow">Среднее ожидание GPU</span><strong>{{ durationText(summary?.avg_queue_wait_ms ?? null) }}</strong><small>{{ (summary?.queue_timed_request_count ?? 0).toLocaleString('ru-RU') }} измерено</small></div>
      <div><span class="eyebrow">Средняя обработка</span><strong>{{ durationText(summary?.avg_duration_ms ?? null) }}</strong><small>{{ (summary?.timed_request_count ?? 0).toLocaleString('ru-RU') }} с измеренным временем</small></div>
      <div class="request-token-summary"><span class="eyebrow">Токены · подтверждённые upstream</span><strong>{{ tokenCountText(summary?.token_usage.prompt_tokens_total ?? null) }} вход. / {{ tokenCountText(summary?.token_usage.completion_tokens_total ?? null) }} выход.</strong><small>{{ requestCountText(summary?.token_usage.measured_request_count ?? 0) }} с usage из {{ requestCountText(summary?.request_count ?? 0) }}; отсутствующие значения не считаются нулём</small></div>
      <div class="export-actions">
        <button class="button button-secondary" :disabled="total === 0 || exporting !== ''" @click="downloadExport('csv')"><Download :size="15" />{{ exporting === 'csv' ? 'Готовлю CSV…' : 'CSV всего периода' }}</button>
        <button class="button button-secondary" :disabled="total === 0 || exporting !== ''" @click="downloadExport('json')">{{ exporting === 'json' ? 'Готовлю JSON…' : 'JSON всего периода' }}</button>
      </div>
      <p v-if="exportError" class="export-error" role="alert">{{ exportError }}</p>
    </div>

    <TelemetryLineChart v-if="filtersReady"
      title="Время ответа по истории запросов"
      :subtitle="latencySubtitle"
      :series="latencySeries"
      unit="мс"
      :expected-interval-seconds="latencyResolution"
    />

    <TelemetryLineChart v-if="filtersReady"
      title="Токены по интервалам запросов"
      :subtitle="tokenUsageSubtitle"
      :series="tokenUsageSeries"
      unit="токенов"
      :expected-interval-seconds="latencyResolution"
    />

    <div v-if="(loading || !filtersReady) && !items.length" class="surface loading-state"><div><div class="spinner" /><span>{{ filtersReady ? 'Загружаю историю запросов…' : 'Восстанавливаю сохранённые фильтры…' }}</span></div></div>
    <div v-else-if="items.length" class="surface request-table-wrap">
      <div class="request-table-toolbar"><span>Настройте видимость колонок для своей учётной записи.</span><TableColumnChooser v-model="visibleTableColumns" table="requests" :columns="tableColumns" /></div>
      <table class="data-table request-table">
        <thead><tr><th v-if="hasTableColumn('started')">Начало после подготовки</th><th v-if="hasTableColumn('model')">Модель</th><th v-if="hasTableColumn('api')">API</th><th v-if="hasTableColumn('status')">Состояние</th><th v-if="hasTableColumn('client')">Клиент</th><th v-if="hasTableColumn('queue')">Очередь GPU</th><th v-if="hasTableColumn('first_output')">До вывода · шлюз</th><th v-if="hasTableColumn('duration')">Обработка</th><th></th></tr></thead>
        <tbody>
          <template v-for="item in items" :key="item.request_id">
            <tr>
              <td v-if="hasTableColumn('started')"><time :datetime="item.started_at">{{ dateText(item.started_at) }}</time></td>
              <td v-if="hasTableColumn('model')" class="model-cell">{{ modelName(item.model_id) }}</td>
              <td v-if="hasTableColumn('api')">{{ endpointLabel(item.endpoint) }}</td>
              <td v-if="hasTableColumn('status')"><span class="request-status" :class="`status-${item.status}`"><span class="status-dot" />{{ statusLabel(item.status) }}</span></td>
              <td v-if="hasTableColumn('client')">{{ sourceLabel(item.client_source) }}</td>
              <td v-if="hasTableColumn('queue')">{{ durationText(item.queue_wait_ms) }}</td>
              <td v-if="hasTableColumn('first_output')">{{ durationText(item.gateway_first_output_ms) }}</td>
              <td v-if="hasTableColumn('duration')">{{ durationText(item.duration_ms) }}</td>
              <td><button class="details-button" :aria-expanded="expandedId === item.request_id" @click="toggleDetails(item.request_id)">{{ expandedId === item.request_id ? 'Скрыть' : 'Детали' }}</button></td>
            </tr>
            <tr v-if="expandedId === item.request_id" class="request-detail-row">
              <td :colspan="visibleTableColumns.length + 1">
                <dl class="request-details">
                  <div><dt>Request ID</dt><dd class="mono">{{ item.request_id }}</dd></div>
                  <div><dt>Начало после получения GPU-слота</dt><dd>{{ dateText(item.started_at, true) }}</dd></div>
                  <div><dt>Завершение</dt><dd>{{ item.finished_at ? dateText(item.finished_at, true) : 'Ещё выполняется' }}</dd></div>
                  <div><dt>HTTP статус</dt><dd>{{ item.http_status ?? 'Недоступен' }}</dd></div>
                  <div><dt>Ожидание GPU-слота</dt><dd>{{ durationText(item.queue_wait_ms) }}<small>внутри ресурсного шлюза до выдачи слота</small></dd></div>
                  <div><dt>Слот llama.cpp</dt><dd>{{ item.llama_slot_id === null ? 'Не подтверждён' : `#${item.llama_slot_id}` }}<small>{{ slotBasisLabel(item.slot_assignment_basis) }}</small></dd></div>
                  <div><dt>Первый потоковый вывод</dt><dd>{{ durationText(item.backend_first_output_ms) }}<small> после получения GPU-слота</small></dd></div>
                  <div><dt>До первого вывода на шлюзе</dt><dd>{{ durationText(item.gateway_first_output_ms) }}<small>от полного тела запроса; включает ожидание GPU и подготовку модели, не клиентскую сеть</small></dd></div>
                  <div><dt>Длительность обработки</dt><dd>{{ durationText(item.duration_ms) }}<small> без ожидания очереди</small></dd></div>
                  <div><dt>Нормализованная ошибка</dt><dd>{{ errorLabel(item.error_code) }}</dd></div>
                  <div><dt>Входные / выходные токены</dt><dd>{{ tokenCountText(item.prompt_tokens) }} / {{ tokenCountText(item.completion_tokens) }}<small>{{ item.token_usage_source === 'upstream_sse' ? 'счётчики переданы сервером модели в потоковом ответе SSE' : 'сервер модели не передал счётчики' }}</small></dd></div>
                  <div><dt>Токены рассуждения / кэш входа</dt><dd>{{ tokenCountText(item.reasoning_tokens) }} / {{ tokenCountText(item.cached_prompt_tokens) }}</dd></div>
                  <div><dt>Окно выходных фрагментов</dt><dd>{{ durationText(item.decode_window_ms) }}<small>между первым и последним SSE chunk; это не точная скорость decode</small></dd></div>
                  <div><dt>Источник</dt><dd>{{ sourceLabel(item.client_source) }}<small>{{ item.client_source_basis === 'reported_user_agent' ? 'самозаявленная метка User-Agent; может быть подделана' : 'источник определить не удалось' }}</small></dd></div>
                  <div><dt>Содержимое запроса</dt><dd>Не сохраняется</dd></div>
                </dl>
              </td>
            </tr>
          </template>
        </tbody>
      </table>

      <div class="request-cards">
        <article v-for="item in items" :key="item.request_id" class="request-card">
          <div class="request-card-top"><span class="request-status" :class="`status-${item.status}`"><span class="status-dot" />{{ statusLabel(item.status) }}</span><time :datetime="item.started_at">{{ dateText(item.started_at) }}</time></div>
          <strong class="model-cell">{{ modelName(item.model_id) }}</strong>
          <div class="request-card-meta"><span>{{ endpointLabel(item.endpoint) }}</span><span>Обработка {{ durationText(item.duration_ms) }}</span></div>
          <button class="details-button" :aria-expanded="expandedId === item.request_id" @click="toggleDetails(item.request_id)">{{ expandedId === item.request_id ? 'Скрыть подробности' : 'Подробности' }}</button>
          <dl v-if="expandedId === item.request_id" class="request-details mobile-request-details">
            <div><dt>Request ID</dt><dd class="mono">{{ item.request_id }}</dd></div>
            <div><dt>Клиент</dt><dd>{{ sourceLabel(item.client_source) }}<small>{{ item.client_source_basis === 'reported_user_agent' ? 'самозаявленная метка User-Agent' : 'источник неизвестен' }}</small></dd></div>
            <div><dt>Ожидание GPU</dt><dd>{{ durationText(item.queue_wait_ms) }}</dd></div>
            <div><dt>Слот llama.cpp</dt><dd>{{ item.llama_slot_id === null ? 'Не подтверждён' : `#${item.llama_slot_id}` }}<small>{{ slotBasisLabel(item.slot_assignment_basis) }}</small></dd></div>
            <div><dt>До первого вывода на шлюзе</dt><dd>{{ durationText(item.gateway_first_output_ms) }}<small>от полного тела запроса; без клиентской сети</small></dd></div>
            <div><dt>Первый потоковый вывод после подготовки</dt><dd>{{ durationText(item.backend_first_output_ms) }} после GPU-слота</dd></div>
            <div><dt>Обработка</dt><dd>{{ durationText(item.duration_ms) }} без очереди</dd></div>
            <div><dt>HTTP статус</dt><dd>{{ item.http_status ?? 'Недоступен' }}</dd></div>
            <div><dt>Ошибка</dt><dd>{{ errorLabel(item.error_code) }}</dd></div>
            <div><dt>Входные / выходные токены</dt><dd>{{ tokenCountText(item.prompt_tokens) }} / {{ tokenCountText(item.completion_tokens) }}<small>{{ item.token_usage_source === 'upstream_sse' ? 'подтверждено полем usage в потоковом ответе SSE' : 'счётчики не переданы' }}</small></dd></div>
            <div><dt>Токены рассуждения / кэш входа</dt><dd>{{ tokenCountText(item.reasoning_tokens) }} / {{ tokenCountText(item.cached_prompt_tokens) }}</dd></div>
            <div><dt>Окно выходных фрагментов</dt><dd>{{ durationText(item.decode_window_ms) }}<small>между первым и последним SSE chunk; не точная скорость decode</small></dd></div>
            <div><dt>Содержимое запроса</dt><dd>Не сохраняется</dd></div>
          </dl>
        </article>
      </div>
    </div>
    <section v-if="selectedRequest" class="request-hardware-timeline">
      <header class="surface request-timeline-heading">
        <div><p class="eyebrow">Снимок телеметрии по времени</p><h2>Оборудование рядом с запросом</h2>
          <p>Показаны фактические серверные измерения за интервал запроса. Совпадение по времени не подтверждает, что этот запрос вызвал нагрузку; графики GPU агрегируют все карты.</p></div>
        <span>{{ dateText(selectedRequest.started_at) }} — {{ selectedRequest.finished_at ? dateText(selectedRequest.finished_at) : 'запрос ещё выполняется' }}</span>
      </header>
      <div v-if="timelineForSelected?.loading" class="surface request-timeline-state">Загружаю сохранённые измерения оборудования…</div>
      <div v-else-if="timelineForSelected?.error" class="alert alert-error" role="alert">{{ timelineForSelected.error }}</div>
      <div v-else-if="timelineForSelected?.range && timelineForSelected.series" class="request-timeline-content">
        <p class="request-timeline-note">{{ timelineForSelected.range.truncated ? 'Окно превышает лимит детализации в один час: показан последний час перед завершением.' : 'Период включает измеренное ожидание GPU и по 30 секунд до и после запроса.' }} GPU-графики используют не более {{ timelineForSelected.series.counts.maxGpuCardsPerBucket }} карт с измерениями одновременно; доля VRAM рассчитывается по картам с известной общей памятью. Пропуски не заполняются.</p>
        <div v-if="timelineForSelected.series.counts.gpuBuckets === 0 && timelineForSelected.series.counts.systemSamples === 0" class="surface request-timeline-state">За этот интервал сохранённых измерений нет.</div>
        <div v-else class="request-timeline-grid">
          <TelemetryLineChart title="Средняя загрузка всех GPU" subtitle="Среднее по измеренным картам в каждом интервале" :series="timelineChart('gpuUtilization', 'Загрузка GPU', '#2563eb')" unit="%" :min="0" :max="100" :expected-interval-seconds="5" />
          <TelemetryLineChart title="Максимальная температура GPU" subtitle="Самое высокое измерение среди доступных карт" :series="timelineChart('gpuMaxTemperature', 'Максимум GPU', '#dc2626')" unit="°C" :expected-interval-seconds="5" />
          <TelemetryLineChart title="Использование VRAM" subtitle="Сумма занятой памяти относительно суммы доступной VRAM" :series="timelineChart('gpuVramPercent', 'VRAM всех GPU', '#7c3aed')" unit="%" :min="0" :max="100" :expected-interval-seconds="5" />
          <TelemetryLineChart title="Мощность видеокарт" subtitle="Сумма измеренной мощности GPU; не потребление сервера из розетки" :series="timelineChart('gpuPower', 'GPU', '#d97706')" unit="Вт" :expected-interval-seconds="5" />
          <TelemetryLineChart title="Загрузка CPU" subtitle="Серверное измерение collector" :series="timelineChart('cpuUtilization', 'CPU', '#0891b2')" unit="%" :min="0" :max="100" :expected-interval-seconds="5" />
          <TelemetryLineChart title="Использование RAM" subtitle="Занятая память относительно общей RAM" :series="timelineChart('memoryPercent', 'RAM', '#16a34a')" unit="%" :min="0" :max="100" :expected-interval-seconds="5" />
        </div>
      </div>
    </section>
    <div v-if="filtersReady && !loading && !items.length" class="surface request-empty"><ClipboardList :size="25" /><strong>{{ errorMessage ? 'История временно недоступна' : 'За выбранный период запросов нет' }}</strong><span>{{ errorMessage ? 'Проверьте collector, Host Agent и соединение с базой данных.' : 'Измените период или фильтры. Новые записи появятся после поступления событий от ресурсного шлюза.' }}</span></div>

    <footer v-if="items.length" class="request-pagination">
      <span>Показаны {{ rangeStart }}–{{ rangeEnd }} из {{ total.toLocaleString('ru-RU') }}</span>
      <div><button class="button button-secondary" :disabled="loading || page <= 1" @click="load(page - 1)"><ChevronLeft :size="16" /> Назад</button><button class="button button-secondary" :disabled="loading || page >= lastPage" @click="load(page + 1)">Далее <ChevronRight :size="16" /></button></div>
    </footer>
  </section>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { ClipboardList, ChevronLeft, ChevronRight, Download, RefreshCw, Search, ShieldCheck, TriangleAlert } from 'lucide-vue-next';
import api from '@/api/api';
import { formatDateTime, formatTime } from '@/utils/timezone.mjs';
import type { LlmRequestHistoryItem, LlmRequestHistoryResponse, LlmRequestLatencyBucket, LlmRequestTokenUsageBucket, ModelTelemetry } from '@/api/api';
import TelemetryLineChart, { type TelemetryChartSeries } from '@/components/TelemetryLineChart.vue';
import TelemetryPeriodControl from '@/components/TelemetryPeriodControl.vue';
import TableColumnChooser from '@/components/TableColumnChooser.vue';
import { resolveTelemetryPeriod, telemetryPeriodOptions, type TelemetryPeriodRange } from '@/utils/telemetryPeriod';
import { downloadAuthorizedFile } from '@/utils/downloadAuthorized.mjs';
import { buildRequestTimeline, requestTimelineRange } from '@/utils/requestTimeline.mjs';
import { normalizeLlmRequestFilters } from '@/utils/llmRequestFilters.mjs';

const items = ref<LlmRequestHistoryItem[]>([]);
const tableColumns = [
  { id: 'started', label: 'Начало' }, { id: 'model', label: 'Модель' }, { id: 'api', label: 'API' },
  { id: 'status', label: 'Состояние' }, { id: 'client', label: 'Клиент' }, { id: 'queue', label: 'Ожидание GPU' },
  { id: 'first_output', label: 'До первого вывода · шлюз' }, { id: 'duration', label: 'Обработка' },
];
const visibleTableColumns = ref(tableColumns.map((column) => column.id));
const hasTableColumn = (id: string) => visibleTableColumns.value.includes(id);
const models = ref<ModelTelemetry[]>([]);
const period = ref(localStorage.getItem('llm_requests_period') || '24h');
const range = ref(resolveTelemetryPeriod(period.value));
const requestId = ref('');
const modelId = ref('');
const status = ref('');
const endpoint = ref('');
const clientSource = ref('');
const page = ref(1);
const lastPage = ref(0);
const total = ref(0);
const summary = ref<LlmRequestHistoryResponse['meta']['summary'] | null>(null);
const clientSources = ref<LlmRequestHistoryResponse['meta']['client_sources']>([]);
const latencyHistory = ref<LlmRequestLatencyBucket[]>([]);
const tokenUsageHistory = ref<LlmRequestTokenUsageBucket[]>([]);
const latencyResolution = ref(60);
const expandedId = ref('');
const requestTimelines = ref<Record<string, { loading: boolean; error: string; range: ReturnType<typeof requestTimelineRange>; series: ReturnType<typeof buildRequestTimeline> | null }>>({});
const updatedAt = ref<Date | null>(null);
const loading = ref(false);
const filtersReady = ref(false);
const savingFilters = ref(false);
const exporting = ref<'' | 'csv' | 'json'>('');
const exportError = ref('');
const autoRefresh = ref(true);
const errorMessage = ref('');
const filterPreferenceNotice = ref('');
const periodLabel = ref('Последние 24 часа');
const latencySubtitle = computed(() => `Время до вывода на шлюзе начинается после получения полного тела запроса, включает очередь GPU и подготовку модели, но исключает сеть клиента. Backend first output и обработка начинаются после подготовки. Шаг: ${latencyResolution.value >= 3600 ? `${latencyResolution.value / 3600} ч` : `${latencyResolution.value / 60} мин`}.`);
const latencySeries = computed<TelemetryChartSeries[]>(() => [
  { name: 'Ожидание GPU · среднее', color: '#d97706', values: latencyHistory.value.map((bucket) => [bucket.bucket_at, bucket.queue_wait_avg_ms] as [string, number | null]) },
  { name: 'До первого вывода на шлюзе · среднее', color: '#0891b2', values: latencyHistory.value.map((bucket) => [bucket.bucket_at, bucket.gateway_first_output_avg_ms] as [string, number | null]) },
  { name: 'До первого вывода · среднее', color: '#2563eb', values: latencyHistory.value.map((bucket) => [bucket.bucket_at, bucket.first_output_avg_ms] as [string, number | null]) },
  { name: 'Обработка · среднее', color: '#7c3aed', values: latencyHistory.value.map((bucket) => [bucket.bucket_at, bucket.duration_avg_ms] as [string, number | null]) },
]);
const tokenUsageSubtitle = computed(() => {
  const promptCoverage = tokenUsageHistory.value.reduce((sum, bucket) => sum + bucket.prompt_token_request_count, 0);
  const completionCoverage = tokenUsageHistory.value.reduce((sum, bucket) => sum + bucket.completion_token_request_count, 0);
  return `Только upstream SSE usage; кэш — подмножество входных токенов. Покрытие в интервалах: ${promptCoverage.toLocaleString('ru-RU')} вход. / ${completionCoverage.toLocaleString('ru-RU')} выход. запросов. Нет измерений — разрыв, не ноль.`;
});
const tokenUsageSeries = computed<TelemetryChartSeries[]>(() => [
  { name: 'Входные', color: '#2563eb', values: tokenUsageHistory.value.map((bucket) => [bucket.bucket_at, bucket.prompt_tokens] as [string, number | null]) },
  { name: 'Выходные', color: '#7c3aed', values: tokenUsageHistory.value.map((bucket) => [bucket.bucket_at, bucket.completion_tokens] as [string, number | null]) },
  { name: 'Кэш входа · часть входных', color: '#0891b2', values: tokenUsageHistory.value.map((bucket) => [bucket.bucket_at, bucket.cached_prompt_tokens] as [string, number | null]) },
]);
const rangeStart = computed(() => total.value ? (page.value - 1) * 50 + 1 : 0);
const rangeEnd = computed(() => Math.min(page.value * 50, total.value));
const selectedRequest = computed(() => items.value.find(item => item.request_id === expandedId.value) ?? null);
const timelineForSelected = computed(() => expandedId.value ? requestTimelines.value[expandedId.value] ?? null : null);
let liveTimer: number | undefined;
let timelineLoadGeneration = 0;

async function load(nextPage = 1, silent = false): Promise<void> {
  if (!filtersReady.value || loading.value) return;
  loading.value = !silent;
  page.value = nextPage;
  try {
    const response = await api.llmRequests.history({
      from: range.value.from.toISOString(), to: range.value.to.toISOString(), page: nextPage, per_page: 50,
      model_id: modelId.value || undefined, status: status.value || undefined, endpoint: endpoint.value || undefined,
      client_source: clientSource.value ? clientSource.value as LlmRequestHistoryItem['client_source'] : undefined,
      request_id: requestId.value.trim() || undefined,
    });
    items.value = response.data.data ?? [];
    total.value = response.data.meta.total;
    summary.value = response.data.meta.summary;
    clientSources.value = response.data.meta.client_sources ?? [];
    latencyHistory.value = response.data.meta.latency_history ?? [];
    tokenUsageHistory.value = response.data.meta.token_usage_history ?? [];
    latencyResolution.value = response.data.meta.latency_resolution_seconds ?? 60;
    lastPage.value = response.data.meta.last_page;
    page.value = response.data.meta.current_page;
    if (!silent) {
      expandedId.value = '';
      requestTimelines.value = {};
      timelineLoadGeneration += 1;
    }
    updatedAt.value = new Date();
    errorMessage.value = '';
  } catch (error) {
    if (!silent) console.error('Ошибка чтения истории запросов LLM:', error);
    errorMessage.value = 'Не удалось получить историю. Проверьте авторизацию, collector и доступность MariaDB.';
    if (!silent) {
      items.value = [];
      total.value = 0;
      summary.value = null;
      clientSources.value = [];
      latencyHistory.value = [];
      tokenUsageHistory.value = [];
      lastPage.value = 0;
    }
  } finally { if (!silent) loading.value = false; }
}
function applyPeriod(next: TelemetryPeriodRange): void {
  if (!filtersReady.value) return;
  range.value = next;
  periodLabel.value = telemetryPeriodOptions.find(([value]) => value === period.value)?.[1] ?? 'Выбранный период';
  void load(1);
}
function currentRequestFilters() {
  return {
    model_id: modelId.value,
    status: status.value,
    endpoint: endpoint.value,
    client_source: clientSource.value,
    request_id: requestId.value.trim(),
  };
}
function applyRequestFilters(filters: ReturnType<typeof currentRequestFilters>): void {
  modelId.value = filters.model_id;
  status.value = filters.status;
  endpoint.value = filters.endpoint;
  clientSource.value = filters.client_source;
  requestId.value = filters.request_id;
}
async function restoreRequestFilters(): Promise<void> {
  const controller = new AbortController();
  const preferenceTimeout = window.setTimeout(() => controller.abort(), 5000);
  try {
    const response = await api.llmRequestFilterPreferences.get(controller.signal);
    const filters = normalizeLlmRequestFilters(response.data.data);
    applyRequestFilters(filters);
    writeRequestFiltersFallback(filters);
  } catch {
    try { applyRequestFilters(normalizeLlmRequestFilters(JSON.parse(readRequestFiltersFallback() ?? '{}'))); } catch { /* Invalid local preference is ignored. */ }
    filterPreferenceNotice.value = 'Не удалось прочитать фильтры профиля; использую локальные настройки.';
  } finally {
    window.clearTimeout(preferenceTimeout);
  }
  filtersReady.value = true;
  await load(1);
}
function readRequestFiltersFallback(): string | null {
  try { return localStorage.getItem('llm_requests_filters'); } catch { return null; }
}
function writeRequestFiltersFallback(filters: ReturnType<typeof currentRequestFilters>): void {
  try { localStorage.setItem('llm_requests_filters', JSON.stringify(filters)); } catch { /* Browser storage is an optional fallback. */ }
}
async function saveRequestFilters(): Promise<void> {
  const filters = currentRequestFilters();
  writeRequestFiltersFallback(filters);
  savingFilters.value = true;
  try {
    const response = await api.llmRequestFilterPreferences.save(filters);
    applyRequestFilters(normalizeLlmRequestFilters(response.data.data));
    filterPreferenceNotice.value = '';
  } catch {
    filterPreferenceNotice.value = 'Не удалось синхронизировать фильтры с профилем; локальная копия сохранена.';
  } finally { savingFilters.value = false; }
}
async function applyFilters(): Promise<void> { await saveRequestFilters(); void load(1); }
async function clearFilters(): Promise<void> {
  requestId.value = ''; modelId.value = ''; status.value = ''; endpoint.value = ''; clientSource.value = '';
  await saveRequestFilters();
  void load(1);
}
function toggleDetails(id: string): void {
  if (expandedId.value === id) {
    expandedId.value = '';
    timelineLoadGeneration += 1;
    return;
  }
  expandedId.value = id;
  requestTimelines.value = {};
  void loadRequestTimeline(id);
}
async function loadRequestTimeline(id: string): Promise<void> {
  if (requestTimelines.value[id]) return;
  const request = items.value.find(item => item.request_id === id);
  if (!request) return;
  const range = requestTimelineRange(request);
  if (!range) {
    requestTimelines.value[id] = { loading: false, error: 'Исторический снимок доступен после завершения запроса и только в пределах сохранённого периода.', range: null, series: null };
    return;
  }
  const generation = ++timelineLoadGeneration;
  requestTimelines.value[id] = { loading: true, error: '', range, series: null };
  try {
    const [gpuResponse, systemResponse] = await Promise.all([
      api.telemetry.gpuHistory(range.from, range.to, 1000),
      api.telemetry.systemHistory(range.from, range.to, 300),
    ]);
    if (generation !== timelineLoadGeneration || expandedId.value !== id) return;
    requestTimelines.value[id] = {
      loading: false, error: '', range,
      series: buildRequestTimeline(gpuResponse.data.data ?? [], systemResponse.data.data ?? [], 5),
    };
  } catch {
    if (generation !== timelineLoadGeneration || expandedId.value !== id) return;
    requestTimelines.value[id] = { loading: false, error: 'Не удалось прочитать авторизованную историю GPU и системы за этот интервал.', range, series: null };
  }
}
function timelineChart(key: 'gpuUtilization' | 'gpuMaxTemperature' | 'gpuVramPercent' | 'gpuPower' | 'cpuUtilization' | 'memoryPercent', name: string, color: string): TelemetryChartSeries[] {
  const values = timelineForSelected.value?.series?.[key] ?? [];
  return values.length ? [{ name, color, values }] : [];
}
function modelName(id: string | null): string { return id ? models.value.find((model) => model.model_id === id)?.display_name ?? id : 'Неизвестная модель'; }
function endpointLabel(value: string): string { return ({ chat_completions: 'Chat Completions', responses: 'Responses', completions: 'Completions', embeddings: 'Embeddings' } as Record<string, string>)[value] ?? value; }
function sourceLabel(value: LlmRequestHistoryItem['client_source']): string { return ({ opencode: 'OpenCode · заявлено', codex: 'Codex · заявлено', open_webui: 'Open WebUI · заявлено', unknown: 'Неизвестный клиент' } as Record<LlmRequestHistoryItem['client_source'], string>)[value] ?? 'Неизвестный клиент'; }
function slotBasisLabel(value: LlmRequestHistoryItem['slot_assignment_basis']): string {
  return value === 'model_profile_parallel_1' ? 'Профиль модели: parallel = 1'
    : value === 'vision_service_parallel_1' ? 'Служба Vision: один слот'
      : 'Конфигурация слота не подтверждена';
}
function statusLabel(value: string): string { return ({ in_progress: 'Выполняется', completed: 'Завершён', error: 'Ошибка', cancelled: 'Отменён' } as Record<string, string>)[value] ?? value; }
function errorLabel(value: string | null): string { return value ? ({ upstream_http_error: 'HTTP-ошибка от сервера модели', upstream_timeout: 'Таймаут сервера модели', upstream_failure: 'Ошибка сервера модели', request_cancelled: 'Запрос отменён' } as Record<string, string>)[value] ?? value : 'Нет'; }
function durationText(value: number | null): string { return value === null ? 'Недоступно' : value < 1000 ? `${value} мс` : `${(value / 1000).toLocaleString('ru-RU', { maximumFractionDigits: 2 })} с`; }
function tokenCountText(value: number | null | undefined): string { return value === null || value === undefined ? 'Недоступно' : value.toLocaleString('ru-RU'); }
function requestCountText(value: number | null | undefined): string {
  const count = typeof value === 'number' && Number.isSafeInteger(value) && value >= 0 ? value : 0;
  const mod100 = count % 100;
  const mod10 = count % 10;
  const noun = mod100 >= 11 && mod100 <= 14 ? 'запросов' : mod10 === 1 ? 'запрос' : mod10 >= 2 && mod10 <= 4 ? 'запроса' : 'запросов';
  return `${count.toLocaleString('ru-RU')} ${noun}`;
}
function dateText(value: string, seconds = false): string {
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? 'Недоступно' : formatDateTime(date, { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', ...(seconds ? { second: '2-digit' } : {}) });
}
async function downloadExport(format: 'csv' | 'json'): Promise<void> {
  if (exporting.value || total.value === 0) return;
  const token = localStorage.getItem('auth_token');
  if (!token) {
    exportError.value = 'Сеанс авторизации завершён. Войдите в панель и повторите выгрузку.';
    return;
  }
  exporting.value = format;
  exportError.value = '';
  const url = api.llmRequests.exportUrl({
    format, from: range.value.from.toISOString(), to: range.value.to.toISOString(),
    model_id: modelId.value || undefined, status: status.value || undefined,
    endpoint: endpoint.value || undefined, client_source: clientSource.value ? clientSource.value as LlmRequestHistoryItem['client_source'] : undefined,
    request_id: requestId.value.trim() || undefined,
  });
  const filename = `llm-requests-${range.value.from.toISOString().slice(0, 10)}-${range.value.to.toISOString().slice(0, 10)}.${format}`;
  try {
    await downloadAuthorizedFile({ url, filename, token });
  } catch (error) {
    if (error instanceof DOMException && error.name === 'AbortError') return;
    exportError.value = error instanceof Error ? error.message : 'Не удалось скачать экспорт. Повторите попытку.';
  } finally { exporting.value = ''; }
}

onMounted(() => {
  periodLabel.value = telemetryPeriodOptions.find(([value]) => value === period.value)?.[1] ?? 'Последние 24 часа';
  void api.models.list().then((response) => { models.value = response.data.data ?? []; }).catch(() => { models.value = []; });
  void restoreRequestFilters();
  liveTimer = window.setInterval(() => {
    if (!filtersReady.value || period.value !== 'live' || !autoRefresh.value || document.visibilityState !== 'visible') return;
    range.value = resolveTelemetryPeriod('live');
    void load(page.value, true);
  }, 5000);
});
onUnmounted(() => { if (liveTimer !== undefined) window.clearInterval(liveTimer); });
</script>

<style scoped>
.request-privacy { align-items: flex-start; line-height: 1.55; }
.request-table-toolbar { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 12px 14px; border-bottom: 1px solid var(--border); color: var(--muted); font-size: 11px; }
.live-refresh-button[aria-pressed="true"] { color: var(--success, #15803d); }
.request-filters { display: grid; grid-template-columns: minmax(190px,1.2fr) repeat(4,minmax(140px,1fr)) auto; align-items: end; gap: 12px; margin-bottom: 14px; padding: 14px; }
.client-source-summary { display: grid; grid-template-columns: repeat(auto-fit,minmax(190px,1fr)); gap: 10px; margin-bottom: 14px; }
.client-source-card { display: grid; gap: 4px; min-width: 0; padding: 12px 14px; }
.client-source-card > span,.client-source-card small { color: var(--muted); font-size: 11px; }
.client-source-card strong { color: var(--ink); font-size: 20px; font-variant-numeric: tabular-nums; }
.request-filters label { display: grid; min-width: 0; gap: 6px; color: var(--muted); font-size: 11px; font-weight: 600; }
.request-filters input, .request-filters select { width: 100%; min-width: 0; min-height: 38px; padding: 0 10px; border: 1px solid var(--border); border-radius: 9px; color: var(--ink); background: var(--surface); font-size: 12px; }
.request-filter-actions { display: flex; gap: 8px; }
.request-filter-actions .button { white-space: nowrap; }
.request-filter-preference { grid-column: 1 / -1; margin: -4px 0 0; color: var(--muted); font-size: 11px; }
.request-filter-preference-error { color: var(--warning-ink, #9a5b00); }
.request-summary { display: grid; grid-template-columns: repeat(3,minmax(0,1fr)); align-items: center; gap: 14px; margin-bottom: 14px; padding: 14px 16px; }
.request-summary > div { display: grid; gap: 4px; min-width: 0; }
.request-summary strong { color: var(--ink); font-size: 20px; font-variant-numeric: tabular-nums; }
.request-summary small, .request-summary .eyebrow { color: var(--muted); font-size: 10px; }
.export-actions { display: flex; flex-wrap: wrap; justify-content: flex-start; gap: 8px; }
.export-error { grid-column: 1 / -1; margin: -4px 0 0; color: var(--danger, #b42318); font-size: 11px; }
.request-table-wrap { overflow-x: auto; overscroll-behavior-x: contain; }
.request-table { width: 100%; min-width: 1020px; border-collapse: collapse; text-align: left; }
.request-table th, .request-table td { padding: 11px 12px; border-bottom: 1px solid var(--border); white-space: nowrap; font-size: 11px; }
.request-table th { color: var(--muted); font-weight: 650; background: color-mix(in srgb, var(--surface) 88%, var(--ink) 4%); }
.request-table td { color: var(--ink); }
.model-cell { max-width: 210px; overflow: hidden; text-overflow: ellipsis; }
.request-status { display: inline-flex; align-items: center; gap: 7px; color: var(--muted); font-size: 11px; }
.request-status .status-dot { width: 7px; height: 7px; border-radius: 50%; background: currentColor; }
.status-completed { color: var(--success, #15803d); }
.status-error { color: var(--danger, #b91c1c); }
.status-in_progress { color: var(--primary); }
.status-cancelled { color: #a16207; }
.details-button { padding: 5px 8px; border: 0; border-radius: 7px; color: var(--primary); background: transparent; font-size: 11px; font-weight: 650; cursor: pointer; }
.details-button:hover { background: color-mix(in srgb, var(--primary) 8%, transparent); }
.request-detail-row > td { padding: 14px 18px; background: color-mix(in srgb, var(--surface) 90%, var(--primary) 5%); white-space: normal; }
.request-details { display: grid; grid-template-columns: repeat(4,minmax(0,1fr)); gap: 14px; margin: 0; }
.request-details > div { min-width: 0; display: grid; gap: 4px; }
.request-details dt { color: var(--muted); font-size: 10px; }
.request-details dd { margin: 0; color: var(--ink); font-size: 11px; overflow-wrap: anywhere; }
.request-details dd small { color: var(--muted); }
.mono { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; }
.request-cards { display: none; }
.request-empty { display: grid; min-height: 230px; place-content: center; justify-items: center; gap: 10px; padding: 24px; color: var(--muted); text-align: center; }
.request-empty strong { color: var(--ink); font-size: 14px; }
.request-empty span { max-width: 460px; font-size: 11px; line-height: 1.5; }
.request-pagination { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-top: 12px; color: var(--muted); font-size: 11px; }
.request-pagination > div { display: flex; gap: 8px; }
.request-pagination .button { min-height: 34px; }
.request-hardware-timeline { display: grid; gap: 12px; margin-top: 14px; }
.request-timeline-heading { display: flex; align-items: flex-start; justify-content: space-between; gap: 18px; padding: 16px; }
.request-timeline-heading h2 { margin: 3px 0 6px; color: var(--ink); font-size: 15px; }
.request-timeline-heading p:not(.eyebrow) { max-width: 760px; margin: 0; color: var(--muted); font-size: 11px; line-height: 1.5; }
.request-timeline-heading > span { flex: 0 0 auto; color: var(--muted); font-size: 10px; }
.request-timeline-note { margin: 0; color: var(--muted); font-size: 10px; }
.request-timeline-grid { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 12px; }
.request-timeline-grid > * { min-width: 0; }
.request-timeline-state { padding: 20px; color: var(--muted); font-size: 12px; }
@media (max-width: 1200px) { .request-summary { grid-template-columns: repeat(3,minmax(0,1fr)); } .export-actions { grid-column: 1 / -1; justify-content: flex-start; } }
@media (max-width: 1050px) { .request-filters { grid-template-columns: repeat(2,minmax(0,1fr)); } .request-filter-actions { justify-content: flex-end; } }
@media (max-width: 700px) { .request-summary { grid-template-columns: repeat(2,minmax(0,1fr)); } .export-actions { grid-column: 1 / -1; justify-content: flex-start; } .request-table { display: none; } .request-table-toolbar { display: none; } .request-cards { display: grid; gap: 10px; padding: 10px; } .request-card { display: grid; gap: 10px; min-width: 0; padding: 13px; border: 1px solid var(--border); border-radius: 11px; } .request-card-top, .request-card-meta { display: flex; align-items: center; justify-content: space-between; gap: 10px; } .request-card-top time, .request-card-meta { color: var(--muted); font-size: 10px; } .request-card > strong { max-width: 100%; } .mobile-request-details { grid-template-columns: repeat(2,minmax(0,1fr)); padding-top: 10px; border-top: 1px solid var(--border); } .request-pagination { align-items: flex-start; flex-direction: column; } }
@media (max-width: 700px) { .request-timeline-heading { display: grid; } .request-timeline-heading > span { white-space: normal; } .request-timeline-grid { grid-template-columns: minmax(0,1fr); } }
@media (max-width: 430px) { .request-filters { grid-template-columns: minmax(0,1fr); } .request-filter-actions { display: grid; grid-template-columns: 1fr 1fr; } .request-summary { gap: 12px; } .request-pagination > div { width: 100%; } .request-pagination .button { flex: 1; justify-content: center; } }
</style>
