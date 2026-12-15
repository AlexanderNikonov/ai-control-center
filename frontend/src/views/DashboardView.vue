<template>
  <section class="page-view">
    <header class="page-heading">
      <div class="page-heading-copy">
        <p class="eyebrow">Мониторинг</p>
        <h1 class="page-title">Обзор инфраструктуры</h1>
        <p class="page-description">Текущее состояние сервера, памяти и видеокарт.</p>
      </div>
      <div class="page-actions">
        <span class="updated-note">{{ updatedAt ? `Обновлено ${formatTime(updatedAt)}` : 'Ожидание данных' }}</span>
        <button class="button button-secondary" :aria-expanded="preferencesOpen" @click="preferencesOpen = !preferencesOpen">{{ preferencesOpen ? 'Закрыть настройку' : 'Настроить обзор' }}</button>
        <button class="button button-secondary" :disabled="refreshing" @click="refresh()">
          <RefreshCw :size="15" :class="{ spinning: refreshing }" /> Обновить
        </button>
      </div>
    </header>

    <div v-if="errorMessage" class="alert alert-error" role="alert">
      <TriangleAlert :size="17" /> <span>{{ errorMessage }}</span>
    </div>

    <section v-if="preferencesOpen" class="surface dashboard-preferences" aria-label="Настройка Dashboard">
      <header><div><strong>Виджеты обзора</strong><small>Порядок и видимость сохраняются для вашего пользователя.</small></div>
        <label class="dashboard-layout-choice">Расположение
          <select v-model="dashboardLayout"><option value="balanced">Сбалансированное</option><option value="wide">На всю ширину</option></select>
        </label>
      </header>
      <ol class="dashboard-widget-settings">
        <li v-for="(widget, index) in dashboardWidgetSettings" :key="widget.id">
          <label><input v-model="visibleWidgets" type="checkbox" :value="widget.id" :disabled="visibleWidgets.length === 1 && visibleWidgets[0] === widget.id" /><span>{{ widget.label }}</span></label>
          <div><button class="button button-secondary" :disabled="index === 0" :aria-label="`Переместить ${widget.label} выше`" @click="moveWidget(index, -1)">↑</button><button class="button button-secondary" :disabled="index === dashboardWidgetSettings.length - 1" :aria-label="`Переместить ${widget.label} ниже`" @click="moveWidget(index, 1)">↓</button></div>
        </li>
      </ol>
      <div class="dashboard-preferences-footer"><span v-if="preferenceMessage" role="status">{{ preferenceMessage }}</span><button class="button button-primary" :disabled="preferencesSaving" @click="saveDashboardPreferences">{{ preferencesSaving ? 'Сохраняю…' : 'Сохранить раскладку' }}</button></div>
    </section>

    <div v-if="loading" class="surface loading-state">
      <div><div class="spinner" /><span>Загружаю телеметрию сервера…</span></div>
    </div>

    <div v-else class="dashboard-widgets" :class="`dashboard-layout-${dashboardLayout}`">
      <div v-if="isWidgetVisible('summary')" class="dashboard-widget" :style="widgetStyle('summary')">
      <div class="metric-grid">
        <article class="metric-card">
          <div class="metric-top"><span class="metric-label">Средняя загрузка GPU</span><span class="metric-icon"><Cpu :size="17" /></span></div>
          <div class="metric-value">{{ gpuAverage == null ? '—' : `${gpuAverage.toFixed(0)}%` }}</div>
          <div class="metric-subtitle">{{ utilizationCoverage }} карт с измерением</div>
        </article>
        <article class="metric-card">
          <div class="metric-top"><span class="metric-label">Видеопамять</span><span class="metric-icon"><Database :size="17" /></span></div>
          <div class="metric-value metric-value-compact">{{ formatMemory(gpuMemoryUsed) }}</div>
          <div class="metric-subtitle">из {{ formatMemory(gpuMemoryTotal) }} · {{ memoryCoverage }} карт</div>
        </article>
        <article class="metric-card">
          <div class="metric-top"><span class="metric-label">Свободная VRAM</span><span class="metric-icon"><Database :size="17" /></span></div>
          <div class="metric-value metric-value-compact">{{ formatMemory(gpuMemoryFree) }}</div>
          <div class="metric-subtitle">{{ memoryCoverage }} карт с полными показаниями</div>
        </article>
        <article class="metric-card">
          <div class="metric-top"><span class="metric-label">Температура GPU</span><span class="metric-icon"><Thermometer :size="17" /></span></div>
          <div class="metric-value">{{ maxGpuTemperature == null ? '—' : `${maxGpuTemperature}°` }}</div>
          <div class="metric-subtitle">максимум среди карт</div>
        </article>
        <article class="metric-card">
          <div class="metric-top"><span class="metric-label">Средняя температура</span><span class="metric-icon"><Thermometer :size="17" /></span></div>
          <div class="metric-value">{{ averageGpuTemperature == null ? '—' : `${averageGpuTemperature.toFixed(1)}°` }}</div>
          <div class="metric-subtitle">{{ temperatureCoverage }} карт с показаниями</div>
        </article>
        <article class="metric-card">
          <div class="metric-top"><span class="metric-label">Максимальная загрузка GPU</span><span class="metric-icon"><Activity :size="17" /></span></div>
          <div class="metric-value">{{ maxGpuUtilization == null ? '—' : `${maxGpuUtilization}%` }}</div>
          <div class="metric-subtitle">{{ utilizationCoverage }} карт с измерением</div>
        </article>
        <article class="metric-card">
          <div class="metric-top"><span class="metric-label">Мощность видеокарт</span><span class="metric-icon"><Zap :size="17" /></span></div>
          <div class="metric-value">{{ totalGpuPower == null ? '—' : `${totalGpuPower.toFixed(0)} Вт` }}</div>
          <div class="metric-subtitle">сумма показаний {{ powerCoverage }} · не мощность из розетки</div>
        </article>
        <article class="metric-card">
          <div class="metric-top"><span class="metric-label">Оперативная память</span><span class="metric-icon"><Database :size="17" /></span></div>
          <div class="metric-value metric-value-compact">{{ formatBytes(systemInfo?.memory?.used) }}</div>
          <div class="metric-subtitle">из {{ formatBytes(systemInfo?.memory?.total) }} · доступно {{ formatBytes(systemInfo?.memory?.available) }}</div>
        </article>
        <article class="metric-card">
          <div class="metric-top"><span class="metric-label">Swap</span><span class="metric-icon"><Database :size="17" /></span></div>
          <div class="metric-value metric-value-compact">{{ formatBytes(systemInfo?.memory?.swap_used) }}</div>
          <div class="metric-subtitle">из {{ formatBytes(systemInfo?.memory?.swap_total) }}</div>
        </article>
        <article class="metric-card">
          <div class="metric-top"><span class="metric-label">Свободно на диске</span><span class="metric-icon"><Database :size="17" /></span></div>
          <div class="metric-value metric-value-compact">{{ formatBytes(systemInfo?.disk?.ai?.free) }}</div>
          <div class="metric-subtitle">/srv/ai · системный раздел {{ formatBytes(systemInfo?.disk?.root?.free) }}</div>
        </article>
        <article class="metric-card">
          <div class="metric-top"><span class="metric-label">CPU</span><span class="metric-icon"><Activity :size="17" /></span></div>
          <div class="metric-value">{{ systemInfo?.cpu?.usage == null ? '—' : `${systemInfo.cpu.usage}%` }}</div>
          <div class="metric-subtitle">средняя загрузка: {{ systemInfo?.load?.['1_minute']?.toFixed(2) ?? '—' }}</div>
        </article>
      </div>
      </div>

      <section v-if="isWidgetVisible('ai-platform')" class="ai-status-section dashboard-widget" :style="widgetStyle('ai-platform')">
        <div class="section-heading">
          <div>
            <h2>AI-платформа</h2>
            <p>Состояние из последнего сохранённого снимка маршрутизатора llama.cpp</p>
          </div>
          <RouterLink to="/models" class="text-link">Все модели →</RouterLink>
        </div>
        <div v-if="modelLoadError" class="alert alert-info" role="status">
          <TriangleAlert :size="17" /><span>{{ modelLoadError }}</span>
        </div>
        <template v-else-if="models.length">
          <div class="ai-summary-grid">
            <article class="surface ai-summary-card ai-current-model">
              <span class="ai-card-label">Текущая модель</span>
              <strong>{{ currentModelSummary.name }}</strong>
              <span class="ai-model-state" :class="`ai-state-${currentModelSummary.state}`">
                <i aria-hidden="true" />{{ currentModelSummary.label }}
              </span>
              <small>{{ modelSnapshotAge }}</small>
              <small v-if="summaryModel?.latest_lifecycle_observed_at" :title="'Время регистрации перехода маршрутизатором; фактическое изменение могло произойти между опросами.'">
                Последняя смена статуса замечена: {{ modelStatusLabel(summaryModel.latest_lifecycle_to_status ?? 'unknown') }} · {{ formatDateTime(summaryModel.latest_lifecycle_observed_at, { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' }) }}
              </small>
            </article>
            <article class="surface ai-summary-card">
              <span class="ai-card-label">Запросы сейчас</span>
              <strong>{{ modelGauge('requests_processing') }}</strong>
              <small>обрабатываются по данным llama.cpp</small>
            </article>
            <article class="surface ai-summary-card">
              <span class="ai-card-label">Очередь</span>
              <strong>{{ modelGauge('requests_deferred') }}</strong>
              <small>отложенные запросы в маршрутизаторе</small>
            </article>
            <article class="surface ai-summary-card">
              <span class="ai-card-label">Контекст слота</span>
              <strong>{{ currentModelContext }}</strong>
              <small>фактический n_ctx, если слот сообщает значение</small>
            </article>
          </div>
          <div class="dashboard-token-totals" aria-label="Суммарные токены сегодня по UTC">
            <div class="dashboard-token-heading"><strong>Токены за сегодня (UTC)</strong><small>{{ dailyTokenSummary }}</small></div>
            <div v-if="dailyTokenError" class="alert alert-info" role="status">{{ dailyTokenError }}</div>
            <div class="metric-grid dashboard-token-grid">
              <article class="metric-card"><div class="metric-top"><span class="metric-label">Входящие токены</span><span class="metric-icon"><Activity :size="17" /></span></div><div class="metric-value metric-value-compact">{{ formatTokenCount(dailyTokenTotals.prompt.tokens) }}</div><div class="metric-subtitle">{{ tokenCoverageLabel(dailyTokenTotals.prompt) }}</div></article>
              <article class="metric-card"><div class="metric-top"><span class="metric-label">Из них из кэша</span><span class="metric-icon"><Database :size="17" /></span></div><div class="metric-value metric-value-compact">{{ formatTokenCount(dailyTokenTotals.cached.tokens) }}</div><div class="metric-subtitle">{{ tokenCoverageLabel(dailyTokenTotals.cached) }} · отдельный счётчик cache reuse</div></article>
              <article class="metric-card"><div class="metric-top"><span class="metric-label">Исходящие токены</span><span class="metric-icon"><Activity :size="17" /></span></div><div class="metric-value metric-value-compact">{{ formatTokenCount(dailyTokenTotals.output.tokens) }}</div><div class="metric-subtitle">{{ tokenCoverageLabel(dailyTokenTotals.output) }}</div></article>
            </div>
          </div>
          <div class="ai-model-list" aria-label="Состояние обнаруженных моделей">
            <RouterLink v-for="model in models" :key="model.model_id" class="ai-model-row" :to="`/models/${encodeURIComponent(model.model_id)}`">
              <span class="ai-model-name">{{ model.display_name }}</span>
              <span class="ai-model-state" :class="`ai-state-${modelState(model).state}`"><i aria-hidden="true" />{{ modelState(model).label }}</span>
              <span class="ai-model-slots">{{ slotSummary(model) }}</span>
            </RouterLink>
          </div>
        </template>
        <div v-else class="surface ai-empty-state">Каталог моделей ещё не сохранён. Источник не заменён фиктивными данными.</div>
        <template v-if="loadedModels.length">
          <div class="section-heading dashboard-llm-heading">
            <div><h3>Производительность LLM: {{ periodLabel }}</h3><p>Исторические счётчики llama.cpp; скорость вычислена по измеренным дельтам, не по отдельным запросам.</p></div>
            <span v-if="llmHistoryUpdatedAt" class="updated-note">Снимок {{ formatTime(llmHistoryUpdatedAt) }}</span>
          </div>
          <div v-if="llmHistoryError" class="alert alert-info" role="status">{{ llmHistoryError }}</div>
          <div class="telemetry-chart-grid dashboard-llm-charts">
            <TelemetryLineChart title="Prefill" subtitle="Обработка входящих токенов, агрегированно по модели" :series="llmPromptSeries" unit="ток./с" :min="0" :expected-interval-seconds="llmResolutionSeconds" @time-selected="loadHistoricalSnapshot" />
            <TelemetryLineChart title="Decode" subtitle="Генерация исходящих токенов, агрегированно по модели" :series="llmDecodeSeries" unit="ток./с" :min="0" :expected-interval-seconds="llmResolutionSeconds" @time-selected="loadHistoricalSnapshot" />
            <TelemetryLineChart title="Кэш входных токенов" subtitle="Повторно использованные prompt tokens; NULL и сбросы счётчиков не считаются нулём" :series="llmCacheSeries" unit="ток./с" :min="0" :expected-interval-seconds="llmResolutionSeconds" @time-selected="loadHistoricalSnapshot" />
            <TelemetryLineChart title="Использование контекста слота" subtitle="Активные prompt tokens / фактический context-per-slot; показываются только валидные измерения" :series="llmContextSeries" unit="%" :min="0" :max="100" :expected-interval-seconds="llmResolutionSeconds" @time-selected="loadHistoricalSnapshot" />
          </div>
          <p v-if="!llmHistoryError && !llmPromptSeries.some(series => series.values.some(point => point[1] !== null)) && !llmDecodeSeries.some(series => series.values.some(point => point[1] !== null))" class="dashboard-llm-empty">Для выбранного периода пока недостаточно двух согласованных измерений счётчиков. История не заменяется нулями.</p>
        </template>
        <div class="section-heading dashboard-llm-heading">
          <div><h3>Задержка запросов</h3><p>Среднее по сохранённым запросам за период; ожидание очереди и получения GPU-слота не входит.</p></div>
          <RouterLink to="/requests" class="text-link">История запросов →</RouterLink>
        </div>
        <div v-if="requestLatencyError" class="alert alert-info" role="status">{{ requestLatencyError }}</div>
        <div v-else-if="requestHistoryHasData" class="telemetry-chart-grid dashboard-llm-charts">
          <TelemetryLineChart title="Первый вывод и длительность запроса" subtitle="Обе метрики начинаются после получения GPU-слота; это не end-to-end TTFT" :series="requestLatencySeries" unit="мс" :min="0" :expected-interval-seconds="requestLatencyResolutionSeconds" @time-selected="loadHistoricalSnapshot" />
          <TelemetryLineChart title="Число запросов и ошибок" subtitle="Запросы по времени начала; ошибки выделены отдельно, нули означают измеренный ноль" :series="requestVolumeSeries" unit="запросов" :min="0" :expected-interval-seconds="requestLatencyResolutionSeconds" @time-selected="loadHistoricalSnapshot" />
        </div>
        <div v-else class="surface dashboard-event-empty">За выбранный период нет запросов с измеренной задержкой.</div>
      </section>

      <section v-if="isWidgetVisible('events')" class="dashboard-events-section dashboard-widget" :style="widgetStyle('events')">
        <div class="section-heading">
          <div><h2>События выбранного периода</h2><p>До 8 последних нормализованных отметок; тексты исходных журналов не передаются в графики</p></div>
          <RouterLink to="/logs" class="text-link">Все журналы →</RouterLink>
        </div>
        <div v-if="eventError" class="surface dashboard-event-empty">{{ eventError }}</div>
        <div v-else-if="recentEvents.length" class="dashboard-event-list surface">
          <article v-for="event in recentEvents" :key="`${event.event_code}:${event.occurred_at}:${event.source_unit}`" class="dashboard-event-row">
            <span class="dashboard-event-severity" :class="`severity-${event.severity}`">{{ severityLabel(event.severity) }}</span>
            <div class="dashboard-event-copy"><strong>{{ event.event_code }}</strong><span>{{ event.message }}</span></div>
            <time :datetime="event.occurred_at">{{ eventTime(event.occurred_at) }}</time>
          </article>
        </div>
        <div v-else class="surface dashboard-event-empty">За выбранное окно новых нормализованных событий нет. Исходные тексты журналов в Dashboard не выводятся.</div>
      </section>

      <section v-if="isWidgetVisible('gpus')" class="dashboard-widget" :style="widgetStyle('gpus')">
      <div class="section-heading">
        <div><h2>Видеокарты</h2><p>Загрузка и занятая память по каждой карте</p></div>
        <RouterLink to="/gpu" class="text-link">Подробно →</RouterLink>
      </div>
      <div v-if="gpus.length" class="gpu-summary-grid">
        <article v-for="gpu in gpus" :key="gpu.gpu_uuid || gpu.gpu_index" class="gpu-summary-card">
          <div class="gpu-summary-head">
            <strong :title="gpu.gpu_name">{{ shortName(gpu.gpu_name) }}</strong>
            <span class="gpu-index">GPU {{ gpu.gpu_index }}</span>
          </div>
          <div class="progress-track" :aria-label="`Загрузка ${gpu.gpu_utilization ?? 0}%`">
            <div class="progress-bar" :style="{ width: `${clampPercent(gpu.gpu_utilization)}%` }" />
          </div>
          <div class="gpu-summary-meta"><span>{{ gpu.gpu_utilization ?? '—' }}% загрузка</span><span>{{ formatMemory(gpu.memory_used) }} VRAM</span></div>
        </article>
      </div>
      <div v-else class="surface loading-state">Сейчас нет данных о видеокартах.</div>
      </section>

      <section v-if="isWidgetVisible('system')" class="dashboard-widget" :style="widgetStyle('system')">
      <div class="section-heading">
        <div><h2>Сервер</h2><p>{{ systemInfo?.hostname || 'Данные хоста' }} · {{ systemInfo?.os || 'Операционная система' }}</p></div>
        <RouterLink to="/system" class="text-link">Сведения о системе →</RouterLink>
      </div>
      <div class="server-summary surface">
        <div><span>Процессор</span><strong>{{ systemInfo?.cpu?.model || '—' }}</strong></div>
        <div><span>Оперативная память</span><strong>{{ systemInfo?.memory ? `${formatBytes(systemInfo.memory.used)} / ${formatBytes(systemInfo.memory.total)}` : '—' }}</strong></div>
        <div><span>Свободно на диске</span><strong>{{ formatBytes(systemInfo?.disk?.ai?.free ?? systemInfo?.disk?.root?.free) }}</strong></div>
        <div><span>Время работы</span><strong>{{ formatUptime(systemInfo?.uptime) }}</strong></div>
      </div>
      </section>

      <section v-if="isWidgetVisible('history')" class="dashboard-widget" :style="widgetStyle('history')">
      <details class="dashboard-history-disclosure" :open="historyExpanded" @toggle="onHistoryToggle">
      <summary class="section-heading telemetry-section-heading dashboard-history-summary" aria-controls="dashboard-history-content">
        <div><h2>История: {{ periodLabel }}</h2><p>Снимки сохраняются постоянно; шаг данных: {{ resolutionLabel }}</p></div>
        <div class="dashboard-history-summary-actions">
          <div class="collector-badge" :class="collectorStatusClass">
            <span class="collector-status-dot" />
            {{ collectorLabel }}
          </div>
          <span class="dashboard-history-toggle-label">{{ historyExpanded ? 'Свернуть графики' : 'Показать 9 графиков' }}</span>
          <ChevronDown :size="16" class="dashboard-history-chevron" :class="{ 'is-expanded': historyExpanded }" aria-hidden="true" />
        </div>
      </summary>
      <div id="dashboard-history-content">
      <div v-if="historyExpanded" class="dashboard-history-content">
      <TelemetryPeriodControl v-model="period" :busy="refreshing" @apply="applyHistoryRange" />
      <p class="dashboard-snapshot-hint">Нажмите на линию графика, чтобы открыть снимок системы, GPU, моделей и запросов на выбранный момент.</p>
      <div class="telemetry-chart-grid">
        <TelemetryLineChart title="Загрузка CPU" subtitle="История Host Agent с отметками событий системы" :series="cpuHistorySeries" :events="dashboardChartEvents" unit="%" :min="0" :max="100" :expected-interval-seconds="resolutionSeconds" @time-selected="loadHistoricalSnapshot" />
        <TelemetryLineChart title="Использование RAM" subtitle="Занятая оперативная память; пропуски остаются видимыми" :series="memoryHistorySeries" :events="dashboardChartEvents" unit="ГиБ" :min="0" :expected-interval-seconds="resolutionSeconds" @time-selected="loadHistoricalSnapshot" />
        <TelemetryLineChart title="Swap" subtitle="Фактически занятая память подкачки; неизвестные точки не интерполируются" :series="swapHistorySeries" :events="dashboardChartEvents" unit="ГиБ" :min="0" :expected-interval-seconds="resolutionSeconds" @time-selected="loadHistoricalSnapshot" />
        <TelemetryLineChart title="Сетевой трафик" subtitle="Скорость по интерфейсам из сохранённых счётчиков; сбросы и пропуски остаются разрывами" :series="networkHistorySeries" :events="dashboardChartEvents" unit="МиБ/с" :min="0" :expected-interval-seconds="resolutionSeconds" @time-selected="loadHistoricalSnapshot" />
        <TelemetryLineChart title="Дисковый ввод-вывод" subtitle="Измеренные чтение и запись по устройствам; это не задержка диска" :series="diskHistorySeries" :events="dashboardChartEvents" unit="МиБ/с" :min="0" :expected-interval-seconds="resolutionSeconds" @time-selected="loadHistoricalSnapshot" />
        <TelemetryLineChart title="Загрузка GPU" subtitle="Линии по UUID; системные метки не указывают на конкретную карту" :series="gpuLoadHistorySeries" :events="dashboardChartEvents" unit="%" :min="0" :max="100" :expected-interval-seconds="resolutionSeconds" @time-selected="loadHistoricalSnapshot" />
        <TelemetryLineChart title="Температуры GPU" subtitle="Только датчики драйвера; системные метки не атрибутируют GPU" :series="gpuTemperatureHistorySeries" :events="dashboardChartEvents" unit="°C" :min="0" :expected-interval-seconds="resolutionSeconds" @time-selected="loadHistoricalSnapshot" />
        <TelemetryLineChart title="Использование VRAM" subtitle="Память каждой GPU по UUID; системные метки дают только временной контекст" :series="gpuMemoryHistorySeries" :events="dashboardChartEvents" unit="ГиБ" :min="0" :expected-interval-seconds="resolutionSeconds" @time-selected="loadHistoricalSnapshot" />
        <TelemetryLineChart title="Мощность GPU" subtitle="Измеренная мощность; системные метки — временной контекст, не атрибуция. Не wall power." :series="gpuPowerHistorySeries" :events="dashboardChartEvents" unit="Вт" :min="0" :expected-interval-seconds="resolutionSeconds" @time-selected="loadHistoricalSnapshot" />
      </div>
      </div>
      </div>
      </details>
      </section>

      <section v-if="historicalSnapshotAt" class="surface historical-snapshot" aria-live="polite">
        <div class="section-heading">
          <div><h2>Снимок телеметрии на {{ formatDateTime(historicalSnapshotAt, { dateStyle: 'medium', timeStyle: 'medium' }) }}</h2><p>Выбрана точка графика. Показаны только сохранённые raw-снимки, измеренные до этого времени и не старше допустимого интервала.</p></div>
          <button type="button" class="button button-secondary" @click="clearHistoricalSnapshot">Закрыть</button>
        </div>
        <div v-if="historicalSnapshotLoading" class="surface dashboard-event-empty">Загружаю снимок…</div>
        <div v-else-if="historicalSnapshotError" class="alert alert-error" role="alert">{{ historicalSnapshotError }}</div>
        <template v-else-if="historicalSnapshot">
          <div class="historical-snapshot-grid">
            <article class="surface historical-snapshot-card">
              <h3>Сервер</h3>
              <p>{{ snapshotEntryLabel(historicalSnapshot.system) }}</p>
              <template v-if="historicalSnapshot.system.data">
                <span>CPU {{ snapshotMetric(historicalSnapshot.system, 'cpu_usage_percent', '%') }}</span>
                <span>RAM {{ snapshotBytes(historicalSnapshot.system, 'memory_used_bytes') }} / {{ snapshotBytes(historicalSnapshot.system, 'memory_total_bytes') }}</span>
                <span>Swap {{ snapshotBytes(historicalSnapshot.system, 'swap_used_bytes') }}</span>
              </template>
            </article>
            <article class="surface historical-snapshot-card">
              <h3>Видеокарты · {{ historicalSnapshot.gpus.length }}</h3>
              <p v-if="!historicalSnapshot.gpus.length">Инвентарь на этот момент недоступен.</p>
              <div v-for="gpu in historicalSnapshot.gpus" :key="gpu.gpu_uuid" class="historical-snapshot-row">
                <strong>GPU {{ gpu.gpu_index }} · {{ gpu.name || gpu.gpu_uuid }}</strong>
                <span v-if="gpu.data">{{ snapshotMetric(gpu, 'gpu_utilization_percent', '%') }} · {{ snapshotMetric(gpu, 'temperature_c', ' °C') }} · VRAM {{ snapshotBytes(gpu, 'memory_used_bytes') }} / {{ snapshotBytes(gpu, 'memory_total_bytes') }}</span>
                <span v-else>{{ snapshotEntryLabel(gpu) }}</span>
              </div>
            </article>
            <article class="surface historical-snapshot-card">
              <h3>Модели · {{ historicalSnapshot.models.length }}</h3>
              <div v-if="!historicalSnapshot.models.length" class="historical-snapshot-row"><span>Нет сохранённого каталога на выбранный момент.</span></div>
              <div v-for="model in historicalSnapshot.models" :key="model.model_id" class="historical-snapshot-row">
                <strong>{{ model.display_name }}</strong>
                <span v-if="model.data">{{ modelStatusLabel(String(model.data.status || 'unknown')) }} · {{ model.data.active_slots ?? '—' }} активных слотов · контекст {{ formatTokenCount(numberOrNull(model.data.context_per_slot)) }}</span>
                <span v-else>{{ snapshotEntryLabel(model) }}</span>
              </div>
            </article>
            <article class="surface historical-snapshot-card">
              <h3>Запросы · {{ historicalSnapshot.active_requests.length }}</h3>
              <p>{{ snapshotRequestNote }}</p>
              <div v-for="request in historicalSnapshot.active_requests" :key="request.request_id" class="historical-snapshot-row">
                <strong>{{ request.model_id || 'Модель не определена' }}</strong>
                <span>{{ request.endpoint }} · {{ clientSourceLabel(request.client_source) }} · {{ formatDateTime(request.started_at, { timeStyle: 'medium' }) }}</span>
              </div>
          <p v-if="historicalSnapshotMeta?.active_requests_truncated">Показаны первые 100 совпавших запросов.</p>
            </article>
          </div>
        </template>
        <div v-else class="surface dashboard-event-empty">На сервере нет сохранённых данных для временного снимка.</div>
      </section>
    </div>
  </section>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { RouterLink } from 'vue-router';
import { Activity, ChevronDown, Cpu, Database, RefreshCw, Thermometer, TriangleAlert, Zap } from 'lucide-vue-next';
import api from '@/api/api';
import { formatDateTime, formatTime } from '@/utils/timezone.mjs';
import type { DashboardPreferences, GpuMetric, HistoricalTelemetrySnapshot, HistoricalSnapshotEntry, JournalEvent, LlmRequestLatencyBucket, ModelRuntimeSample, ModelTelemetry, TelemetryHistoryPoint } from '@/api/api';
import TelemetryLineChart, { type TelemetryChartSeries } from '@/components/TelemetryLineChart.vue';
import TelemetryPeriodControl from '@/components/TelemetryPeriodControl.vue';
import { getMonitorRefreshMs } from '@/utils/preferences';
import { shouldPollLiveTelemetry } from '@/utils/liveTelemetryPolling.mjs';
import { resolveTelemetryPeriod, type TelemetryPeriodRange } from '@/utils/telemetryPeriod';
import { mergeTelemetryHistoryRows, nextTelemetryHistoryFrom } from '@/utils/incrementalTelemetryHistory.mjs';
import { selectTelemetryChartEvents } from '@/utils/telemetryChartEvents.mjs';
import { modelRatePoints, stableModelColor } from '@/utils/modelComparison.mjs';
import { sumModelTokenDeltas } from '@/utils/modelTokenTotals.mjs';
import { makeRequestLatencySeries, makeRequestVolumeSeries } from '@/utils/requestLatency.mjs';

interface SystemInfo {
  hostname?: string;
  os?: string;
  uptime?: number;
  cpu?: { model?: string; usage?: number };
  load?: { '1_minute'?: number };
  memory?: { used?: number; total?: number; available?: number; swap_used?: number; swap_total?: number };
  disk?: { root?: { free?: number }; ai?: { free?: number } };
}

const loading = ref(true);
const historyMediaQuery = typeof window !== 'undefined' ? window.matchMedia('(min-width: 761px)') : null;
const historyExpanded = ref(historyMediaQuery?.matches ?? true);
const refreshing = ref(false);
const errorMessage = ref('');
const gpus = ref<GpuMetric[]>([]);
const models = ref<ModelTelemetry[]>([]);
const llmHistoryData = ref<Record<string, { samples: ModelRuntimeSample[]; aggregation: 'raw' | 'rollup'; resolutionSeconds: number }>>({});
const llmHistoryError = ref('');
const llmHistoryUpdatedAt = ref<Date | null>(null);
const requestLatencyBuckets = ref<LlmRequestLatencyBucket[]>([]);
const requestLatencyError = ref('');
const requestLatencyResolutionSeconds = ref(300);
interface TokenTotal { tokens: number | null; intervals: number; missingIntervals: number; coverageSeconds: number }
interface DailyTokenTotals { prompt: TokenTotal; cached: TokenTotal; output: TokenTotal; models: number; failedModels: number; sampledAt: Date | null }
const emptyTokenTotal = (): TokenTotal => ({ tokens: null, intervals: 0, missingIntervals: 0, coverageSeconds: 0 });
const dailyTokenTotals = ref<DailyTokenTotals>({ prompt: emptyTokenTotal(), cached: emptyTokenTotal(), output: emptyTokenTotal(), models: 0, failedModels: 0, sampledAt: null });
const dailyTokenError = ref('');
const modelLoadError = ref('');
const systemInfo = ref<SystemInfo | null>(null);
const updatedAt = ref<Date | null>(null);
const systemHistory = ref<TelemetryHistoryPoint[]>([]);
const gpuHistory = ref<TelemetryHistoryPoint[]>([]);
const networkHistory = ref<TelemetryHistoryPoint[]>([]);
const diskHistory = ref<TelemetryHistoryPoint[]>([]);
const recentEvents = ref<JournalEvent[]>([]);
const eventError = ref('');
const preferencesOpen = ref(false);
const preferencesSaving = ref(false);
const preferenceMessage = ref('');
const widgetOrder = ref(['summary', 'ai-platform', 'events', 'gpus', 'system', 'history']);
const visibleWidgets = ref([...widgetOrder.value]);
const dashboardLayout = ref<DashboardPreferences['layout']>('balanced');
const collectorStatus = ref<string>('unknown');
const historicalSnapshotAt = ref<string | null>(null);
const historicalSnapshot = ref<HistoricalTelemetrySnapshot | null>(null);
const historicalSnapshotMeta = ref<{ active_requests_truncated: boolean; request_history_note: string } | null>(null);
const historicalSnapshotLoading = ref(false);
const historicalSnapshotError = ref('');
const snapshotRequestNote = computed(() => historicalSnapshotMeta.value?.request_history_note || 'Связь строится по сохранённым интервалам request lifecycle; потерянные события не восстанавливаются.');
const period = ref(localStorage.getItem('telemetry_history_period') || '30m');
const selectedRange = ref(resolveTelemetryPeriod(period.value));
const resolutionSeconds = ref<number>(5);
let timer: ReturnType<typeof setInterval> | undefined;
let modelTimer: ReturnType<typeof setInterval> | undefined;
let eventTimer: ReturnType<typeof setInterval> | undefined;
let llmHistoryRequest = 0;
let requestLatencyRequest = 0;
let requestLatencyTimer: ReturnType<typeof setInterval> | undefined;
let dailyTokenRequest = 0;
let dailyTokenTimer: ReturnType<typeof setInterval> | undefined;
let historicalSnapshotRequest = 0;

const dashboardChartEvents = computed(() => selectTelemetryChartEvents(recentEvents.value, selectedRange.value.from, selectedRange.value.to, 8));
const periodLabel = computed(() => period.value === 'custom' ? 'произвольный диапазон' : ({
  live: 'последние 5 минут', '5m': 'последние 5 минут', '15m': 'последние 15 минут', '30m': 'последние 30 минут',
  '1h': 'последний час', '3h': 'последние 3 часа', '6h': 'последние 6 часов', '12h': 'последние 12 часов',
  '24h': 'последние 24 часа', today: 'сегодня', yesterday: 'вчера', '7d': 'последние 7 дней', '30d': 'последние 30 дней',
  '90d': 'последние 90 дней', month: 'текущий месяц', 'previous-month': 'предыдущий месяц', '1y': 'последний год', all: 'всё доступное время',
} as Record<string, string>)[period.value] ?? 'последние 30 минут');
const resolutionLabel = computed(() => resolutionSeconds.value < 60 ? '5 секунд' : resolutionSeconds.value < 3600 ? `${resolutionSeconds.value / 60} мин.` : resolutionSeconds.value < 86400 ? `${resolutionSeconds.value / 3600} ч.` : `${resolutionSeconds.value / 86400} дн.`);
const loadedModels = computed(() => models.value.filter(model => model.status === 'loaded' && !isModelStale(model)));
const llmResolutionSeconds = computed(() => Math.max(15, ...loadedModels.value.map(model => llmHistoryData.value[model.model_id]?.resolutionSeconds ?? 15)));
const llmPromptSeries = computed(() => modelRateSeries('prompt_tokens_total', 'prompt_seconds_total', 'вход'));
const llmDecodeSeries = computed(() => modelRateSeries('decode_tokens_total', 'decode_seconds_total', 'выход'));
const llmCacheSeries = computed(() => modelRateSeries('prompt_tokens_cached_total', 'prompt_seconds_total', 'кэш'));
const llmContextSeries = computed(() => loadedModels.value.map(model => {
  const history = llmHistoryData.value[model.model_id];
  const values = (history?.samples ?? []).map(sample => {
    const active = numberOrNull(sample.active_prompt_tokens);
    const context = numberOrNull(sample.context_per_slot);
    const activeSlots = numberOrNull(sample.active_slots);
    return [sample.sampled_at, activeSlots === 1 && active != null && context != null && context > 0 ? Math.min(100, Math.max(0, active / context * 100)) : null] as [string, number | null];
  });
  return { name: model.display_name, color: stableModelColor(model.model_id), values };
}));
const requestLatencySeries = computed(() => makeRequestLatencySeries(requestLatencyBuckets.value));
const requestVolumeSeries = computed(() => makeRequestVolumeSeries(requestLatencyBuckets.value));
const requestHistoryHasData = computed(() => requestVolumeSeries.value.some(series => series.values.some(point => point[1] !== null)));
const dailyTokenSummary = computed(() => {
  const partial = dailyTokenTotals.value.failedModels ? ` · ${dailyTokenTotals.value.failedModels} моделей не ответили` : '';
  const time = dailyTokenTotals.value.sampledAt ? ` · обновлено ${formatTime(dailyTokenTotals.value.sampledAt)}` : '';
  return `Из сохранённых модельных счётчиков · ${dailyTokenTotals.value.models} моделей с данными${partial}${time}`;
});

const utilizationValues = computed(() => gpus.value.flatMap(gpu => gpu.gpu_utilization == null ? [] : [gpu.gpu_utilization]));
const utilizationCoverage = computed(() => `${utilizationValues.value.length}/${gpus.value.length}`);
const gpuAverage = computed(() => utilizationValues.value.length ? utilizationValues.value.reduce((sum, value) => sum + value, 0) / utilizationValues.value.length : null);
const memoryValues = computed(() => gpus.value.map(gpu => ({ used: gpu.memory_used, total: gpu.memory_total, free: gpu.memory_free })));
const memoryCoverage = computed(() => `${memoryValues.value.filter(value => value.used != null && value.total != null && value.free != null).length}/${gpus.value.length}`);
const hasCompleteMemory = computed(() => memoryValues.value.length > 0 && memoryValues.value.every(value => value.used != null && value.total != null && value.free != null));
const gpuMemoryUsed = computed(() => hasCompleteMemory.value ? memoryValues.value.reduce((sum, value) => sum + (value.used ?? 0), 0) : null);
const gpuMemoryTotal = computed(() => hasCompleteMemory.value ? memoryValues.value.reduce((sum, value) => sum + (value.total ?? 0), 0) : null);
const gpuMemoryFree = computed(() => hasCompleteMemory.value ? memoryValues.value.reduce((sum, value) => sum + (value.free ?? 0), 0) : null);
const temperatureValues = computed(() => gpus.value.flatMap(gpu => gpu.temperature == null ? [] : [gpu.temperature]));
const averageGpuTemperature = computed(() => temperatureValues.value.length ? temperatureValues.value.reduce((sum, value) => sum + value, 0) / temperatureValues.value.length : null);
const temperatureCoverage = computed(() => `${temperatureValues.value.length}/${gpus.value.length}`);
const maxGpuTemperature = computed(() => {
  return temperatureValues.value.length ? Math.max(...temperatureValues.value) : null;
});
const maxGpuUtilization = computed(() => utilizationValues.value.length ? Math.max(...utilizationValues.value) : null);
const powerValues = computed(() => gpus.value.flatMap(gpu => gpu.power_usage == null ? [] : [gpu.power_usage]));
const totalGpuPower = computed(() => powerValues.value.length ? powerValues.value.reduce((sum, value) => sum + value, 0) : null);
const powerCoverage = computed(() => `${powerValues.value.length}/${gpus.value.length} GPU`);
const freshModels = computed(() => models.value.filter(model => !isModelStale(model)));
const currentModels = computed(() => freshModels.value.filter(model => model.status === 'loaded'));
const currentModel = computed(() => currentModels.value.find(model => Number(model.requests_processing || 0) > 0) ?? currentModels.value[0] ?? null);
const summaryModel = computed(() => currentModel.value ?? freshModels.value.find(model => ['loading', 'queued', 'unloading'].includes(model.status)) ?? null);
const currentModelSummary = computed(() => {
  if (!freshModels.value.length) return { name: 'Недоступно', state: 'unknown', label: 'Нет свежего снимка' };
  if (currentModels.value.length > 1) return { name: `${currentModels.value.length} модели`, state: 'loaded', label: 'Загружены' };
  if (currentModel.value) return { name: currentModel.value.display_name, state: 'loaded', label: Number(currentModel.value.requests_processing || 0) > 0 ? 'Генерирует или обрабатывает запрос' : 'Загружена, ожидает запрос' };
  const pending = freshModels.value.find(model => ['loading', 'queued', 'unloading'].includes(model.status));
  if (pending) return { name: pending.display_name, state: pending.status, label: modelStatusLabel(pending.status) };
  return { name: 'Нет загруженной модели', state: 'unloaded', label: 'Маршрутизатор не сообщает активную модель' };
});
const modelSnapshotAge = computed(() => {
  const ages = freshModels.value.map(model => model.sample_age_seconds).filter((age): age is number => age != null);
  return ages.length ? `Самый старый свежий снимок: ${Math.max(0, ...ages)} с назад` : 'Время снимка недоступно';
});
const currentModelContext = computed(() => currentModel.value?.context_per_slot == null ? '—' : `${Number(currentModel.value.context_per_slot).toLocaleString('ru-RU')} ток.`);
const collectorLabel = computed(() => ({
  healthy: 'История сохраняется',
  recovering: 'Очередь догоняет БД',
  degraded: 'Сбор работает с ошибками',
  starting: 'Сбор данных запускается',
  unknown: 'Сбор данных не подтверждён',
}[collectorStatus.value] ?? 'Сбор данных недоступен'));
const collectorStatusClass = computed(() => `collector-${collectorStatus.value}`);
const widgetLabels: Record<string, string> = {
  summary: 'Основные показатели', 'ai-platform': 'AI-платформа и модели', events: 'Последние события',
  gpus: 'Видеокарты', system: 'Сервер', history: 'Исторические графики',
};
const dashboardWidgetSettings = computed(() => widgetOrder.value.map((id) => ({ id, label: widgetLabels[id] ?? id })));
const cpuHistorySeries = computed<TelemetryChartSeries[]>(() => [{
  name: 'CPU', color: '#54a6ff',
  values: systemHistory.value.map(point => [point.sampled_at, numberOrNull(point.cpu_usage_percent)] as [string, number | null]),
}]);
const memoryHistorySeries = computed<TelemetryChartSeries[]>(() => [{
  name: 'RAM занята', color: '#ba92ff',
  values: systemHistory.value.map(point => [point.sampled_at, toGiB(numberOrNull(point.memory_used_bytes))] as [string, number | null]),
}]);
const swapHistorySeries = computed<TelemetryChartSeries[]>(() => [{
  name: 'Swap занята', color: '#e99858',
  values: systemHistory.value.map(point => [point.sampled_at, toGiB(numberOrNull(point.swap_used_bytes))] as [string, number | null]),
}]);
const networkHistorySeries = computed(() => counterHistorySeries(networkHistory.value, 'interface_name', 'rx_bytes_total', 'tx_bytes_total', 'Приём', 'Передача'));
const diskHistorySeries = computed(() => counterHistorySeries(diskHistory.value, 'device_name', 'read_bytes_total', 'written_bytes_total', 'Чтение', 'Запись'));
const gpuLoadHistorySeries = computed(() => makeGpuSeries('gpu_utilization_percent'));
const gpuTemperatureHistorySeries = computed(() => makeGpuSeries('temperature_c'));
const gpuMemoryHistorySeries = computed(() => makeGpuSeries('memory_used_bytes'));
const gpuPowerHistorySeries = computed(() => makeGpuSeries('power_usage_watts'));

function clampPercent(value?: number | null): number { return Math.min(100, Math.max(0, value ?? 0)); }
function shortName(value?: string): string { return value?.replace('NVIDIA ', '') || 'Видеокарта'; }
function formatMemory(mb?: number | null): string {
  if (mb == null) return '—';
  return mb >= 1024 ? `${(mb / 1024).toFixed(1)} ГБ` : `${mb} МБ`;
}
function formatBytes(bytes?: number): string {
  if (bytes == null) return '—';
  const units = ['Б', 'КБ', 'МБ', 'ГБ', 'ТБ'];
  let value = bytes; let index = 0;
  while (value >= 1024 && index < units.length - 1) { value /= 1024; index++; }
  return `${value.toFixed(index > 1 ? 1 : 0)} ${units[index]}`;
}
function formatTokenCount(value: number | null): string { return value === null ? '—' : Math.round(value).toLocaleString('ru-RU'); }
function snapshotEntryLabel(entry: HistoricalSnapshotEntry<Record<string, unknown>>): string {
  if (entry.availability === 'stale') return `Последний снимок устарел (${entry.age_seconds ?? '—'} с)`;
  if (entry.availability === 'no_prior_sample') return 'До этой точки измерения нет';
  return entry.sampled_at ? `Снимок ${formatTime(entry.sampled_at)}` : 'Данные недоступны';
}
function snapshotMetric(entry: HistoricalSnapshotEntry<Record<string, unknown>>, key: string, suffix = ''): string {
  const value = entry.data?.[key];
  const number = typeof value === 'number' ? value : typeof value === 'string' && value.trim() !== '' ? Number(value) : Number.NaN;
  return Number.isFinite(number) ? `${number.toLocaleString('ru-RU', { maximumFractionDigits: 1 })}${suffix}` : '—';
}
function snapshotBytes(entry: HistoricalSnapshotEntry<Record<string, unknown>>, key: string): string {
  const value = entry.data?.[key];
  const number = typeof value === 'number' ? value : typeof value === 'string' && value.trim() !== '' ? Number(value) : Number.NaN;
  return Number.isFinite(number) ? formatBytes(number) : '—';
}
function clientSourceLabel(source: string): string {
  return ({ opencode: 'OpenCode', codex: 'Codex', open_webui: 'Open WebUI', unknown: 'Неизвестный клиент' } as Record<string, string>)[source] || 'Неизвестный клиент';
}
async function loadHistoricalSnapshot(timestamp: string): Promise<void> {
  const requestId = ++historicalSnapshotRequest;
  historicalSnapshotAt.value = timestamp;
  historicalSnapshot.value = null;
  historicalSnapshotError.value = '';
  historicalSnapshotLoading.value = true;
  try {
    const response = await api.telemetry.snapshot(timestamp);
    if (requestId === historicalSnapshotRequest) {
      historicalSnapshot.value = response.data.data;
      historicalSnapshotMeta.value = response.data.meta ? {
        active_requests_truncated: response.data.meta.active_requests_truncated,
        request_history_note: response.data.meta.request_history_note,
      } : null;
    }
  } catch {
    if (requestId === historicalSnapshotRequest) historicalSnapshotError.value = 'Не удалось получить сохранённый снимок на выбранный момент.';
  } finally {
    if (requestId === historicalSnapshotRequest) historicalSnapshotLoading.value = false;
  }
}
function clearHistoricalSnapshot(): void {
  historicalSnapshotRequest++;
  historicalSnapshotAt.value = null;
  historicalSnapshot.value = null;
  historicalSnapshotMeta.value = null;
  historicalSnapshotError.value = '';
  historicalSnapshotLoading.value = false;
}
function tokenCoverageLabel(total: TokenTotal): string {
  const minutes = Math.floor(total.coverageSeconds / 60);
  const seconds = Math.round(total.coverageSeconds % 60);
  const covered = minutes ? `${minutes} мин. ${seconds} с` : `${seconds} с`;
  return `учтено ${total.intervals.toLocaleString('ru-RU')} интервалов (${covered}); пропущено ${total.missingIntervals.toLocaleString('ru-RU')} наблюдений`;
}
function formatUptime(seconds?: number): string {
  if (seconds == null) return '—';
  const days = Math.floor(seconds / 86400);
  const hours = Math.floor((seconds % 86400) / 3600);
  return days ? `${days} дн. ${hours} ч.` : `${hours} ч.`;
}

function isModelStale(model: ModelTelemetry): boolean { return model.sample_age_seconds == null || Number(model.sample_age_seconds) > 60; }
function modelStatusLabel(status: string): string {
  return ({ unloaded: 'Выгружена', queued: 'Ожидает загрузки', loading: 'Загружается', loaded: 'Загружена', unloading: 'Выгружается', load_error: 'Ошибка загрузки', unknown: 'Неизвестно' } as Record<string, string>)[status] || 'Неизвестно';
}
function modelState(model: ModelTelemetry): { state: string; label: string } {
  return isModelStale(model) ? { state: 'unknown', label: 'Снимок устарел' } : {
    state: model.status,
    label: model.status === 'loaded' && Number(model.requests_processing || 0) > 0 ? 'Обрабатывает запрос' : modelStatusLabel(model.status),
  };
}
function modelGauge(key: 'requests_processing' | 'requests_deferred'): string {
  const known = freshModels.value.filter(model => model[key] != null);
  return known.length ? known.reduce((sum, model) => sum + Number(model[key] || 0), 0).toLocaleString('ru-RU') : '—';
}
function slotSummary(model: ModelTelemetry): string {
  if (isModelStale(model)) return 'Счётчики недоступны';
  const active = model.active_slots == null ? null : Number(model.active_slots);
  const slots = model.parallel_slots == null ? null : Number(model.parallel_slots);
  return active == null ? 'Слоты недоступны' : `${active}${slots == null ? '' : ` / ${slots}`} активных слотов`;
}

async function refreshModels(loadHistory = false): Promise<void> {
  try {
    const response = await api.models.list();
    models.value = response.data.data ?? [];
    modelLoadError.value = '';
    if (loadHistory) await Promise.all([refreshLlmHistory(selectedRange.value), loadDailyTokenTotals()]);
  } catch {
    modelLoadError.value = 'Не удалось получить сохранённое состояние моделей. Проверьте collector и доступность маршрутизатора.';
  }
}

async function refreshLlmHistory(range: TelemetryPeriodRange, incremental = false): Promise<void> {
  const requestId = ++llmHistoryRequest;
  const active = loadedModels.value;
  if (!active.length) {
    llmHistoryData.value = {};
    llmHistoryError.value = '';
    llmHistoryUpdatedAt.value = new Date();
    return;
  }
  const responses = await Promise.allSettled(active.map(async model => {
    const previous = llmHistoryData.value[model.model_id]?.samples ?? [];
    const historyFrom = incremental ? nextTelemetryHistoryFrom(previous, range.from, 15) ?? range.from : range.from;
    const response = await api.models.history(model.model_id, historyFrom, range.to, 1000);
    return [model.model_id, {
      samples: incremental ? mergeTelemetryHistoryRows(previous, response.data.data ?? [], range.from) : response.data.data ?? [],
      aggregation: response.data.meta?.aggregation ?? 'raw',
      resolutionSeconds: response.data.meta?.resolution_seconds ?? 15,
    }] as const;
  }));
  if (requestId !== llmHistoryRequest) return;
  const next = Object.fromEntries(responses.filter((result): result is PromiseFulfilledResult<readonly [string, { samples: ModelRuntimeSample[]; aggregation: 'raw' | 'rollup'; resolutionSeconds: number }]> => result.status === 'fulfilled').map(result => result.value));
  llmHistoryData.value = next;
  llmHistoryError.value = responses.some(result => result.status === 'rejected')
    ? 'Часть истории llama.cpp недоступна. Для неё оставлены пропуски.'
    : '';
  llmHistoryUpdatedAt.value = new Date();
}

async function loadRequestLatency(): Promise<void> {
  const requestId = ++requestLatencyRequest;
  const { from, to } = selectedRange.value;
  try {
    const response = await api.llmRequests.history({ from: from.toISOString(), to: to.toISOString(), per_page: 1 });
    if (requestId !== requestLatencyRequest) return;
    requestLatencyBuckets.value = response.data.meta.latency_history ?? [];
    requestLatencyResolutionSeconds.value = response.data.meta.latency_resolution_seconds || 300;
    requestLatencyError.value = '';
  } catch {
    if (requestId !== requestLatencyRequest) return;
    requestLatencyError.value = 'История задержек запросов временно недоступна.';
  }
}

async function loadDailyTokenTotals(): Promise<void> {
  const requestId = ++dailyTokenRequest;
  const now = new Date();
  const from = new Date(now);
  from.setUTCHours(0, 0, 0, 0);
  const sources = models.value.filter(model => {
    const sampledAt = model.sampled_at ? Date.parse(model.sampled_at) : NaN;
    return Number.isFinite(sampledAt) && sampledAt >= from.getTime();
  });
  const empty = (): TokenTotal => ({ tokens: null, intervals: 0, missingIntervals: 0, coverageSeconds: 0 });
  if (!sources.length) {
    dailyTokenTotals.value = { prompt: empty(), cached: empty(), output: empty(), models: 0, failedModels: 0, sampledAt: now };
    dailyTokenError.value = 'За текущий UTC-день нет свежих измерений llama.cpp; значение не считается нулём.';
    return;
  }
  const results = await Promise.allSettled(sources.map(async model => {
    const history = await api.models.history(model.model_id, from, now, 2000);
    return {
      modelId: model.model_id,
      samples: history.data.data ?? [],
      aggregation: history.data.meta?.aggregation ?? 'raw' as const,
      resolutionSeconds: history.data.meta?.resolution_seconds ?? 15,
    };
  }));
  if (requestId !== dailyTokenRequest) return;

  const totals = { prompt: empty(), cached: empty(), output: empty() };
  const modelsWithCounters = new Set<string>();
  const add = (target: TokenTotal, summary: ReturnType<typeof sumModelTokenDeltas>, modelId: string): void => {
    if (summary.tokens === null) return;
    target.tokens = (target.tokens ?? 0) + summary.tokens;
    target.intervals += summary.intervals;
    target.missingIntervals += summary.missing_intervals;
    target.coverageSeconds += summary.coverage_seconds;
    modelsWithCounters.add(modelId);
  };
  for (const result of results) {
    if (result.status !== 'fulfilled') continue;
    const { modelId, samples, aggregation, resolutionSeconds } = result.value;
    const tokenSamples = samples as unknown as Array<Record<string, string | number | null | undefined>>;
    add(totals.prompt, sumModelTokenDeltas(tokenSamples, 'prompt_tokens_total', aggregation, from.getTime(), now.getTime(), resolutionSeconds), modelId);
    add(totals.cached, sumModelTokenDeltas(tokenSamples, 'prompt_tokens_cached_total', aggregation, from.getTime(), now.getTime(), resolutionSeconds), modelId);
    add(totals.output, sumModelTokenDeltas(tokenSamples, 'decode_tokens_total', aggregation, from.getTime(), now.getTime(), resolutionSeconds), modelId);
  }
  const failedModels = results.filter(result => result.status === 'rejected').length;
  dailyTokenTotals.value = { ...totals, models: modelsWithCounters.size, failedModels, sampledAt: now };
  dailyTokenError.value = failedModels
    ? `История ${failedModels} модели недоступна; показаны только подтверждённые счётчики остальных.`
    : modelsWithCounters.size === 0
      ? 'За текущий UTC-день нет двух согласованных счётчиков для расчёта дельт.'
      : '';
}

function modelRateSeries(tokenKey: string, secondsKey: string, suffix: string): TelemetryChartSeries[] {
  return loadedModels.value.map(model => {
    const history = llmHistoryData.value[model.model_id];
    const values = modelRatePoints((history?.samples ?? []) as unknown as Array<Record<string, string | number | null | undefined>>, tokenKey, secondsKey, history?.aggregation ?? 'raw')
      .map(point => [point.sampled_at, point.value] as [string, number | null]);
    return { name: `${model.display_name} · ${suffix}`, color: stableModelColor(model.model_id), values };
  });
}

async function refreshEvents(): Promise<void> {
  const { from, to } = selectedRange.value;
  try {
    const response = await api.telemetry.journalEvents({ from: from.toISOString(), to: to.toISOString(), limit: 8 });
    recentEvents.value = response.data.data ?? [];
    eventError.value = '';
  } catch {
    eventError.value = 'Источник событий временно недоступен. Проверьте авторизацию и collector.';
  }
}
function isWidgetVisible(id: string): boolean { return visibleWidgets.value.includes(id); }
function widgetStyle(id: string): { order: number } { return { order: widgetOrder.value.indexOf(id) }; }
function moveWidget(index: number, offset: -1 | 1): void {
  const target = index + offset;
  if (target < 0 || target >= widgetOrder.value.length) return;
  const next = [...widgetOrder.value];
  [next[index], next[target]] = [next[target], next[index]];
  widgetOrder.value = next;
}
async function loadDashboardPreferences(): Promise<void> {
  try {
    const response = await api.dashboardPreferences.get();
    const value = response.data.data;
    if (value.order.length === widgetOrder.value.length && value.order.every(id => id in widgetLabels)) widgetOrder.value = value.order;
    if (value.visible.length > 0 && value.visible.every(id => id in widgetLabels)) visibleWidgets.value = value.visible;
    if (value.layout === 'balanced' || value.layout === 'wide') dashboardLayout.value = value.layout;
  } catch {
    preferenceMessage.value = 'Не удалось прочитать сохранённую раскладку; используются настройки по умолчанию.';
  }
}
async function saveDashboardPreferences(): Promise<void> {
  preferencesSaving.value = true;
  preferenceMessage.value = '';
  const payload: DashboardPreferences = { order: [...widgetOrder.value], visible: [...visibleWidgets.value], layout: dashboardLayout.value };
  try {
    await api.dashboardPreferences.save(payload);
    preferenceMessage.value = 'Раскладка сохранена для вашей учётной записи.';
  } catch {
    preferenceMessage.value = 'Не удалось сохранить раскладку. Проверьте соединение и права доступа.';
  } finally { preferencesSaving.value = false; }
}
function severityLabel(value: JournalEvent['severity']): string {
  return ({ warning: 'Предупреждение', error: 'Ошибка', critical: 'Критично' } as const)[value] ?? 'Событие';
}
function eventTime(value: string): string {
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? 'Время недоступно' : formatDateTime(date, { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' });
}

async function refresh(includeHistory = true, incrementalHistory = false) {
  refreshing.value = true;
  try {
    if (incrementalHistory) selectedRange.value = resolveTelemetryPeriod('live');
    const { from, to } = selectedRange.value;
    const [gpuResponse, systemResponse] = await Promise.all([api.gpu.info(), api.system.info()]);
    gpus.value = gpuResponse.data.data;
    systemInfo.value = systemResponse.data.data;
    updatedAt.value = new Date(gpuResponse.data.updated_at || systemResponse.data.updated_at || Date.now());
    const systemFrom = incrementalHistory ? nextTelemetryHistoryFrom(systemHistory.value, from) ?? from : from;
    const gpuFrom = incrementalHistory ? nextTelemetryHistoryFrom(gpuHistory.value, from) ?? from : from;
    const networkFrom = incrementalHistory ? nextTelemetryHistoryFrom(networkHistory.value, from) ?? from : from;
    const diskFrom = incrementalHistory ? nextTelemetryHistoryFrom(diskHistory.value, from) ?? from : from;
    const historyResults = includeHistory ? await Promise.allSettled([
      api.telemetry.status(),
      api.telemetry.systemHistory(systemFrom.toISOString(), to.toISOString(), 1000),
      api.telemetry.gpuHistory(gpuFrom.toISOString(), to.toISOString(), 1000),
      api.telemetry.networkHistory(networkFrom.toISOString(), to.toISOString(), 1000),
      api.telemetry.diskHistory(diskFrom.toISOString(), to.toISOString(), 1000),
    ]) : [];
    if (includeHistory) {
      if (historyResults[0].status === 'fulfilled') collectorStatus.value = historyResults[0].value.data.data?.collector?.status ?? 'unknown';
      if (historyResults[1].status === 'fulfilled') {
        const rows = historyResults[1].value.data.data ?? [];
        systemHistory.value = incrementalHistory ? mergeTelemetryHistoryRows(systemHistory.value, rows, from) : rows;
        resolutionSeconds.value = historyResults[1].value.data.meta?.resolution_seconds ?? 5;
      }
      if (historyResults[2].status === 'fulfilled') {
        const rows = historyResults[2].value.data.data ?? [];
        gpuHistory.value = incrementalHistory ? mergeTelemetryHistoryRows(gpuHistory.value, rows, from, ['gpu_uuid']) : rows;
      }
      if (historyResults[3].status === 'fulfilled') {
        const rows = historyResults[3].value.data.data ?? [];
        networkHistory.value = incrementalHistory ? mergeTelemetryHistoryRows(networkHistory.value, rows, from, ['interface_name']) : rows;
      }
      if (historyResults[4].status === 'fulfilled') {
        const rows = historyResults[4].value.data.data ?? [];
        diskHistory.value = incrementalHistory ? mergeTelemetryHistoryRows(diskHistory.value, rows, from, ['device_name']) : rows;
      }
      await refreshLlmHistory(selectedRange.value, incrementalHistory);
      await refreshEvents();
    }
    errorMessage.value = '';
  } catch (error) {
    console.error('Ошибка обновления обзора:', error);
    errorMessage.value = 'Не удалось получить телеметрию. Проверьте соединение с сервером.';
  } finally {
    loading.value = false;
    refreshing.value = false;
  }
}

function onHistoryToggle(event: Event): void {
  historyExpanded.value = (event.currentTarget as HTMLDetailsElement).open;
}

function onHistoryViewportChange(event: MediaQueryListEvent): void {
  historyExpanded.value = event.matches;
}

function applyHistoryRange(nextRange: TelemetryPeriodRange) {
  selectedRange.value = nextRange;
  requestLatencyBuckets.value = [];
  requestLatencyError.value = '';
  void refresh();
  void loadRequestLatency();
}

function numberOrNull(value: unknown): number | null {
  if (typeof value !== 'number' && typeof value !== 'string') return null;
  const parsed = Number(value);
  return Number.isFinite(parsed) ? parsed : null;
}
function toGiB(value: number | null): number | null { return value == null ? null : value / (1024 ** 3); }
function counterHistorySeries(rows: TelemetryHistoryPoint[], entityField: string, receiveField: string, sendField: string, receiveLabel: string, sendLabel: string): TelemetryChartSeries[] {
  const grouped = new Map<string, TelemetryHistoryPoint[]>();
  rows.forEach(point => {
    const entity = String(point[entityField] ?? 'неизвестно');
    const values = grouped.get(entity) ?? [];
    values.push(point);
    grouped.set(entity, values);
  });
  const palette = ['#54a6ff', '#e99858', '#7ac78f', '#b08be3', '#d2b553', '#56bdb1'];
  const series: TelemetryChartSeries[] = [];
  [...grouped.entries()].sort(([a], [b]) => a.localeCompare(b)).forEach(([entity, entries], index) => {
    const ordered = [...entries].sort((a, b) => Date.parse(a.sampled_at) - Date.parse(b.sampled_at));
    for (const [field, label, shade] of [[receiveField, receiveLabel, 0], [sendField, sendLabel, 1]] as const) {
      let previous: number | null = null;
      let previousAt: number | null = null;
      const points = ordered.map(point => {
        const time = Date.parse(point.sampled_at);
        const total = numberOrNull(point[field]);
        const delta = numberOrNull(point[`${field}_delta`]);
        const resets = numberOrNull(point[`${field}_counter_resets`]) ?? 0;
        let rate: number | null = null;
        if (resets === 0 && delta != null) {
          const bucketSeconds = numberOrNull(point.bucket_seconds) ?? resolutionSeconds.value;
          if (bucketSeconds > 0) rate = delta / bucketSeconds / (1024 ** 2);
        } else if (resets === 0 && total != null && previous != null && previousAt != null && total >= previous && time > previousAt) {
          rate = (total - previous) / ((time - previousAt) / 1000) / (1024 ** 2);
        }
        previous = total;
        previousAt = Number.isFinite(time) ? time : null;
        return [point.sampled_at, rate] as [string, number | null];
      });
      series.push({ name: `${entity} · ${label}`, color: palette[(index * 2 + shade) % palette.length], values: points });
    }
  });
  return series;
}
function makeGpuSeries(field: 'gpu_utilization_percent' | 'temperature_c' | 'memory_used_bytes' | 'power_usage_watts'): TelemetryChartSeries[] {
  const grouped = new Map<string, TelemetryHistoryPoint[]>();
  for (const point of gpuHistory.value) {
    const uuid = String(point.gpu_uuid ?? 'unknown');
    const rows = grouped.get(uuid) ?? [];
    rows.push(point);
    grouped.set(uuid, rows);
  }
  const palette = ['#53a7ff', '#f28c57', '#91cf74', '#ba92ff', '#e4bd5a', '#58c8bb', '#ef7790', '#8ba6c8', '#d485d0', '#b6c66a'];
  return [...grouped.entries()].map(([uuid, rows]) => {
    const gpu = gpus.value.find(item => item.gpu_uuid === uuid);
    const index = gpu?.gpu_index ?? 0;
    return {
      name: `GPU ${index}`,
      color: palette[index % palette.length],
      values: rows.map(point => {
        const value = numberOrNull(point[field]);
        return [point.sampled_at, field === 'memory_used_bytes' ? toGiB(value) : value] as [string, number | null];
      }),
    };
  });
}

onMounted(() => { historyMediaQuery?.addEventListener('change', onHistoryViewportChange); void refresh(); void refreshModels(); void loadDailyTokenTotals(); void loadRequestLatency(); void loadDashboardPreferences(); timer = setInterval(() => { const live = period.value === 'live'; void refresh(live, live); }, getMonitorRefreshMs()); modelTimer = setInterval(() => void refreshModels(), 15_000); eventTimer = setInterval(() => { if (shouldPollLiveTelemetry(period.value, document.visibilityState === 'visible')) void refreshEvents(); }, 30_000); requestLatencyTimer = setInterval(() => { if (shouldPollLiveTelemetry(period.value, document.visibilityState === 'visible')) void loadRequestLatency(); }, 30_000); dailyTokenTimer = setInterval(() => void loadDailyTokenTotals(), 60_000); });
onUnmounted(() => { historyMediaQuery?.removeEventListener('change', onHistoryViewportChange); if (timer) clearInterval(timer); if (modelTimer) clearInterval(modelTimer); if (eventTimer) clearInterval(eventTimer); if (requestLatencyTimer) clearInterval(requestLatencyTimer); if (dailyTokenTimer) clearInterval(dailyTokenTimer); });
</script>

<style scoped>
.telemetry-section-heading { margin-top: 30px; }
.dashboard-history-disclosure { min-width: 0; }
.dashboard-history-summary { display: flex; justify-content: space-between; gap: 14px; list-style: none; cursor: pointer; }
.dashboard-history-summary::-webkit-details-marker { display: none; }
.dashboard-history-summary > div:first-child { min-width: 0; }
.dashboard-history-summary-actions { display: flex; align-items: center; justify-content: flex-end; gap: 10px; }
.dashboard-history-toggle-label { color: var(--muted); font-size: 10px; white-space: nowrap; }
.dashboard-history-chevron { flex: 0 0 auto; color: var(--muted); transition: transform 160ms ease; }
.dashboard-history-chevron.is-expanded { transform: rotate(180deg); }
.dashboard-history-content { padding-top: 10px; }
.dashboard-llm-heading { margin-top: 24px; }
.dashboard-llm-charts { margin-bottom: 10px; }
.dashboard-llm-empty { color: var(--muted, #777); font-size: .88rem; }
.dashboard-token-totals { display: grid; gap: 8px; margin-top: 12px; }
.dashboard-token-heading { display: flex; align-items: baseline; justify-content: space-between; gap: 12px; }
.dashboard-token-heading strong { color: var(--ink); font-size: 11px; }
.dashboard-token-heading small { color: var(--muted); font-size: 10px; text-align: right; }
.dashboard-token-grid { margin-top: 0; }
.dashboard-widgets { display: flex; width: 100%; flex-direction: column; }
.dashboard-layout-balanced { max-width: 1540px; margin-inline: auto; }
.dashboard-layout-wide { max-width: none; }
.dashboard-widget { min-width: 0; }
.dashboard-preferences { display: grid; gap: 14px; margin-bottom: 16px; padding: 16px; }
.dashboard-preferences > header, .dashboard-preferences-footer { display: flex; align-items: center; justify-content: space-between; gap: 14px; }
.dashboard-preferences > header > div { display: grid; gap: 4px; }
.dashboard-preferences > header strong { color: var(--ink); font-size: 13px; }
.dashboard-preferences small, .dashboard-preferences-footer span { color: var(--muted); font-size: 11px; }
.dashboard-layout-choice { display: grid; gap: 5px; color: var(--muted); font-size: 10px; }
.dashboard-layout-choice select { min-height: 34px; padding: 0 9px; border: 1px solid var(--border); border-radius: 8px; color: var(--ink); background: var(--surface); }
.dashboard-widget-settings { display: grid; gap: 6px; margin: 0; padding: 0; list-style: none; }
.dashboard-widget-settings li { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 7px 0; border-top: 1px solid var(--border); }
.dashboard-widget-settings li label { display: flex; align-items: center; gap: 9px; color: var(--ink); font-size: 11px; }
.dashboard-widget-settings input { accent-color: var(--primary); }
.dashboard-widget-settings li > div { display: flex; gap: 5px; }
.dashboard-widget-settings .button { min-width: 34px; min-height: 32px; justify-content: center; padding: 0 8px; }
.dashboard-preferences-footer .button { flex: 0 0 auto; }
.ai-status-section { margin-top: 28px; }
.dashboard-events-section { margin-top: 28px; }
.dashboard-event-list { display: grid; overflow: hidden; }
.dashboard-event-row { display: grid; grid-template-columns: 132px minmax(0,1fr) 150px; align-items: center; gap: 12px; min-width: 0; padding: 12px 14px; border-bottom: 1px solid var(--border); }
.dashboard-event-row:last-child { border-bottom: 0; }
.dashboard-event-severity { width: fit-content; padding: 4px 7px; border-radius: 6px; background: color-mix(in srgb, var(--muted) 12%, transparent); color: var(--muted); font-size: 10px; font-weight: 650; }
.severity-warning { background: color-mix(in srgb, #d49a32 14%, transparent); color: #a56a00; }
.severity-error, .severity-critical { background: color-mix(in srgb, #d8473e 12%, transparent); color: #b42318; }
.dashboard-event-copy { display: grid; min-width: 0; gap: 3px; }
.dashboard-event-copy strong { color: var(--ink); font-size: 11px; overflow-wrap: anywhere; }
.dashboard-event-copy span { color: var(--muted); font-size: 10px; overflow-wrap: anywhere; }
.dashboard-event-row time { color: var(--muted); font-size: 10px; text-align: right; }
.dashboard-event-empty { padding: 14px; color: var(--muted); font-size: 11px; }
.ai-summary-grid { display: grid; grid-template-columns: repeat(4,minmax(0,1fr)); gap: 12px; }
.ai-summary-card { min-width: 0; display: grid; align-content: start; gap: 8px; padding: 16px; }
.ai-card-label, .ai-summary-card small { color: var(--muted); font-size: 11px; }
.ai-summary-card > strong { min-width: 0; color: var(--ink); font-size: 17px; overflow-wrap: anywhere; }
.ai-current-model > strong { font-size: 15px; }
.ai-model-state { display: inline-flex; min-width: 0; align-items: center; gap: 7px; color: var(--muted); font-size: 11px; }
.ai-model-state i { width: 7px; height: 7px; flex: 0 0 7px; border-radius: 50%; background: #8994a6; }
.ai-state-loaded i { background: #25a46b; }
.ai-state-loading i, .ai-state-queued i, .ai-state-unloading i { background: #d49a32; }
.ai-state-load_error i { background: #d8473e; }
.ai-model-list { display: grid; gap: 1px; margin-top: 12px; overflow: hidden; border: 1px solid var(--border, #e5e9f0); border-radius: 12px; background: var(--border, #e5e9f0); }
.ai-model-row { display: grid; grid-template-columns: minmax(0,1fr) minmax(175px,auto) minmax(145px,auto); align-items: center; gap: 12px; padding: 11px 14px; color: var(--ink); background: var(--surface); text-decoration: none; }
.ai-model-row:hover { background: var(--surface-soft, #f8fafc); }
.ai-model-name { min-width: 0; font-size: 12px; font-weight: 630; overflow-wrap: anywhere; }
.ai-model-slots { color: var(--muted); font-size: 10px; text-align: right; }
.ai-empty-state { padding: 16px; color: var(--muted); font-size: 12px; }
.telemetry-chart-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
.telemetry-chart-grid > :last-child { grid-column: 1 / -1; }
.historical-snapshot { display: grid; gap: 12px; padding: 18px; }
.dashboard-snapshot-hint { margin: 8px 0 0; color: var(--muted); font-size: 11px; }
.historical-snapshot-grid { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 10px; }
.historical-snapshot-card { display: grid; align-content: start; gap: 7px; min-width: 0; padding: 13px; }
.historical-snapshot-card h3, .historical-snapshot-card p { margin: 0; }
.historical-snapshot-card h3 { font-size: 13px; }
.historical-snapshot-card p, .historical-snapshot-card span { color: var(--muted); font-size: 11px; line-height: 1.5; overflow-wrap: anywhere; }
.historical-snapshot-row { display: grid; gap: 2px; padding-top: 6px; border-top: 1px solid var(--line); }
.historical-snapshot-row strong { font-size: 11px; overflow-wrap: anywhere; }
.collector-badge { display: inline-flex; align-items: center; gap: 8px; padding: 7px 10px; border: 1px solid var(--border-subtle, #2c3542); border-radius: 999px; color: var(--text-muted, #9aa8b8); font-size: 12px; white-space: nowrap; }
.collector-status-dot { width: 7px; height: 7px; border-radius: 50%; background: #d3a33c; }
.collector-healthy .collector-status-dot { background: #55c98b; }
.collector-degraded .collector-status-dot { background: #ee7d67; }
.collector-recovering .collector-status-dot { background: #e7b54b; }
@media (max-width: 760px) {
  .dashboard-history-summary { align-items: flex-start; }
  .dashboard-history-summary-actions { align-items: flex-end; flex-direction: column; }
  .dashboard-history-summary .collector-badge { white-space: normal; }
  .dashboard-preferences > header, .dashboard-preferences-footer { align-items: stretch; flex-direction: column; }
  .dashboard-preferences-footer .button { width: 100%; justify-content: center; }
  .dashboard-event-row { grid-template-columns: 100px minmax(0,1fr); align-items: start; }
  .dashboard-event-row time { grid-column: 2; text-align: left; }
  .ai-summary-grid { grid-template-columns: repeat(2,minmax(0,1fr)); }
  .ai-model-row { grid-template-columns: minmax(0,1fr) minmax(140px,auto); }
  .ai-model-slots { grid-column: 1 / -1; text-align: left; }
  .telemetry-chart-grid { grid-template-columns: 1fr; }
  .telemetry-chart-grid > :last-child { grid-column: auto; }
  .historical-snapshot-grid { grid-template-columns: 1fr; }
}
@media (max-width: 520px) {
  .ai-summary-grid { grid-template-columns: 1fr; }
  .telemetry-section-heading { align-items: flex-start; flex-direction: column; }
  .dashboard-history-summary { flex-direction: column; }
  .dashboard-history-summary-actions { width: 100%; align-items: center; flex-direction: row; justify-content: space-between; }
}
</style>
