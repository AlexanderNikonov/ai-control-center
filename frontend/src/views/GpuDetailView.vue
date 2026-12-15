<template>
  <section class="page-view">
    <header class="page-heading">
      <div class="page-heading-copy">
        <p class="eyebrow"><RouterLink to="/gpu" class="back-link">Видеокарты</RouterLink> / История GPU</p>
        <h1 class="page-title">{{ gpu?.name || `GPU ${gpu?.gpu_index ?? ''}` }}</h1>
        <p class="page-description">{{ gpu?.gpu_uuid || uuid }} · {{ gpu?.pci_bus_id || 'PCI Bus ID недоступен' }}</p>
      </div>
      <div class="page-actions">
        <span class="updated-note">{{ updatedAt ? `Измерено ${formatTime(updatedAt)}` : 'Нет измерений' }}</span>
        <button class="button button-secondary" :disabled="loading" @click="loadHistory(range)"><RefreshCw :size="15" :class="{ spinning: loading }" /> Обновить</button>
      </div>
    </header>

    <div v-if="errorMessage" class="alert alert-error" role="alert"><TriangleAlert :size="17" />{{ errorMessage }}</div>
    <div class="alert alert-info gpu-availability-note" role="note">«—» означает, что Host Agent или драйвер не передал измерение. Это не подтверждает, что карта исправна или датчик поддерживается; неподдерживаемые либо отсутствующие данные не вычисляются и не заменяются оценками.</div>
    <div v-if="!gpu && loading" class="surface loading-state"><div><div class="spinner" /><span>Загружаю сведения и историю GPU…</span></div></div>
    <div v-else-if="!gpu" class="surface loading-state">Эта видеокарта не найдена в последнем снимке Host Agent.</div>
    <template v-else>
      <div class="detail-status-row">
        <span class="gpu-index-pill">GPU {{ gpu.gpu_index ?? '—' }}</span>
        <span class="state-pill" :class="temperatureTone">{{ metric(gpu.temperature_c, ' °C') }} · температура</span>
        <span class="state-pill">P-State {{ gpu.pstate ?? '—' }}</span>
        <span class="state-pill">PCIe {{ linkText }}</span>
      </div>

      <TelemetryPeriodControl v-model="period" storage-key="telemetry_history_period" :busy="loading" @apply="loadHistory" />
      <div class="history-meta surface">
        <span>{{ history.length.toLocaleString('ru-RU') }} измерений</span><span>Шаг: {{ resolutionLabel }}</span><span>Интервал: {{ formatDateTime(range.from) }} — {{ formatDateTime(range.to) }}</span>
      </div>

      <nav class="detail-tabs" role="tablist" aria-label="Разделы аналитики GPU">
        <button v-for="(tab, index) in detailTabs" :key="tab.id" type="button" role="tab" :id="`gpu-tab-${tab.id}`" :aria-selected="activeTab === tab.id" :aria-controls="`gpu-panel-${tab.id}`" :tabindex="activeTab === tab.id ? 0 : -1" @click="selectTab(tab.id)" @keydown.right.prevent="focusTab(index + 1)" @keydown.left.prevent="focusTab(index - 1)" @keydown.home.prevent="focusTab(0)" @keydown.end.prevent="focusTab(detailTabs.length - 1)">{{ tab.label }}</button>
      </nav>

      <section v-if="activeTab === 'overview'" id="gpu-panel-overview" class="detail-tab-panel" role="tabpanel" aria-labelledby="gpu-tab-overview">
        <div class="detail-metric-grid">
          <article class="metric-card"><div class="metric-top"><span class="metric-label">Загрузка GPU</span><span class="metric-icon"><Activity :size="17" /></span></div><div class="metric-value">{{ metric(gpu.gpu_utilization_percent, '%') }}</div><div class="metric-subtitle">{{ periodStats('gpu_utilization_percent') }}</div></article>
          <article class="metric-card"><div class="metric-top"><span class="metric-label">Видеопамять</span><span class="metric-icon"><Database :size="17" /></span></div><div class="metric-value metric-value-compact">{{ bytes(gpu.memory_used_bytes) }}</div><div class="metric-subtitle">из {{ bytes(gpu.memory_total_bytes) }} · пик {{ bytes(stats('memory_used_bytes').max) }}</div></article>
          <article class="metric-card"><div class="metric-top"><span class="metric-label">Температура</span><span class="metric-icon"><Thermometer :size="17" /></span></div><div class="metric-value">{{ metric(gpu.temperature_c, '°') }}</div><div class="metric-subtitle">мин {{ metric(stats('temperature_c').min, '°') }} · макс {{ metric(stats('temperature_c').max, '°') }}</div></article>
          <article class="metric-card"><div class="metric-top"><span class="metric-label">Мощность</span><span class="metric-icon"><Zap :size="17" /></span></div><div class="metric-value">{{ metric(gpu.power_usage_watts, ' Вт') }}</div><div class="metric-subtitle">лимит {{ metric(gpu.power_limit_watts, ' Вт') }} · среднее {{ metric(stats('power_usage_watts').avg, ' Вт') }}</div></article>
        </div>
      </section>

      <section v-if="activeTab === 'performance'" id="gpu-panel-performance" class="detail-tab-panel" role="tabpanel" aria-labelledby="gpu-tab-performance">
      <div class="section-heading"><div><h2>Производительность</h2><p>Исторические значения Host Agent; пропущенные измерения не интерполируются.</p></div></div>
      <div class="detail-chart-grid">
        <TelemetryLineChart title="Загрузка GPU" subtitle="Средняя и максимальная за интервал; отметки Xid/AER — временная корреляция" :series="series('gpu_utilization_percent', 'Загрузка GPU', '#5865e8', '%')" :events="gpuChartEvents" unit="%" :min="0" :max="100" :expected-interval-seconds="resolutionSeconds" />
        <TelemetryLineChart title="Загрузка контроллера памяти" subtitle="Доступность зависит от драйвера; отметки Xid/AER — временная корреляция" :series="series('memory_utilization_percent', 'Контроллер памяти', '#2c9b8f', '%')" :events="gpuChartEvents" unit="%" :min="0" :max="100" :expected-interval-seconds="resolutionSeconds" />
      </div>
      </section>

      <section v-if="activeTab === 'thermals'" id="gpu-panel-thermals" class="detail-tab-panel" role="tabpanel" aria-labelledby="gpu-tab-thermals">
      <div class="section-heading"><div><h2>Температуры</h2><p>Температура ядра доступна для этой карты; отсутствующие датчики показаны отдельно.</p></div></div>
      <div class="detail-chart-grid">
        <TelemetryLineChart title="Температура GPU" subtitle="Реальные измерения датчика ядра; Xid/AER отмечены отдельно" :series="series('temperature_c', 'Ядро', '#e27646', '°C')" :events="gpuChartEvents" unit="°C" :expected-interval-seconds="resolutionSeconds" />
        <article class="surface sensor-card"><h3>Дополнительные датчики</h3><dl><div><dt>Температура памяти</dt><dd>{{ sensorValue(gpu.memory_temperature_c) }}</dd></div><div><dt>Максимальная температура кристалла</dt><dd>{{ sensorValue(gpu.hotspot_temperature_c) }}</dd></div><div><dt>Причина ограничения частоты</dt><dd>{{ gpu.throttle_reasons || 'Источник не сообщил причину' }}</dd></div></dl></article>
      </div>
      </section>

      <section v-if="activeTab === 'memory'" id="gpu-panel-memory" class="detail-tab-panel" role="tabpanel" aria-labelledby="gpu-tab-memory">
      <div class="section-heading"><div><h2>Видеопамять</h2><p>Занятая и свободная VRAM по сохранённым снимкам.</p></div></div>
      <TelemetryLineChart title="Занятая видеопамять" subtitle="Значения переведены в ГиБ; Xid/AER — временные отметки" :series="series('memory_used_bytes', 'Занято', '#9165cf', 'ГиБ', 1024 ** 3)" :events="gpuChartEvents" unit="ГиБ" :min="0" :expected-interval-seconds="resolutionSeconds" />
      </section>

      <section v-if="activeTab === 'power'" id="gpu-panel-power" class="detail-tab-panel" role="tabpanel" aria-labelledby="gpu-tab-power">
      <div class="section-heading"><div><h2>Энергопотребление</h2><p>Мощность самой видеокарты; это не измерение потребления всего сервера из розетки.</p></div></div>
      <div class="detail-chart-grid">
        <TelemetryLineChart title="Мощность GPU" subtitle="Текущая измеренная мощность; Xid/AER — временные отметки" :series="series('power_usage_watts', 'Мощность', '#ca9b28', 'Вт')" :events="gpuChartEvents" unit="Вт" :min="0" :expected-interval-seconds="resolutionSeconds" />
        <TelemetryLineChart title="Частоты ядра и памяти" subtitle="Только значения, сообщённые драйвером; Xid/AER — временная корреляция" :series="[...series('graphics_clock_mhz', 'Ядро', '#547fce', 'МГц'), ...series('memory_clock_mhz', 'Память', '#58a889', 'МГц')]" :events="gpuChartEvents" unit="МГц" :min="0" :expected-interval-seconds="resolutionSeconds" />
      </div>
      </section>

      <section v-if="activeTab === 'pcie'" id="gpu-panel-pcie" class="detail-tab-panel" role="tabpanel" aria-labelledby="gpu-tab-pcie">
      <div class="section-heading"><div><h2>PCIe и состояние</h2><p>Фактические значения линка; измерения пропускной способности не выполнялись.</p></div></div>
      <div class="detail-chart-grid">
        <TelemetryLineChart title="Поколение PCIe" :subtitle="`Текущая ширина: ${gpu.pcie_width_current ?? '—'}× · максимум ${gpu.pcie_width_max ?? '—'}× · Xid/AER отмечены отдельно`" :series="series('pcie_generation_current', 'Текущее поколение', '#6477c9', 'Gen')" :events="gpuChartEvents" unit="Gen" :min="1" :expected-interval-seconds="resolutionSeconds" />
        <TelemetryLineChart title="Ширина PCIe link" subtitle="Число согласованных линий; Xid/AER — временные отметки, пропускная способность не вычисляется" :series="series('pcie_width_current', 'Текущее число линий', '#4f9a78', 'линий')" :events="gpuChartEvents" unit="линий" :min="1" :expected-interval-seconds="resolutionSeconds" />
        <article class="surface sensor-card"><h3>Состояние линка и датчики</h3><dl><div><dt>Текущее / максимальное поколение</dt><dd>{{ metric(gpu.pcie_generation_current, ' / Gen ') }}{{ gpu.pcie_generation_max ?? '—' }}</dd></div><div><dt>Текущая / максимальная ширина</dt><dd>{{ gpu.pcie_width_current ?? '—' }}× / {{ gpu.pcie_width_max ?? '—' }}×</dd></div><div><dt>PCIe RX / TX счётчики</dt><dd>{{ counterStatus }}</dd></div><div><dt>Вентилятор</dt><dd>{{ metric(gpu.fan_speed_percent, '%') }}</dd></div></dl></article>
      </div>
      <article class="surface pstate-history"><div><h3>История P-State</h3><p>Для агрегированных данных показана доля сохранённых опросов во временном интервале. Это распределение наблюдений, а не точное время переключения.</p></div>
        <p v-if="!pstateBuckets.length" class="availability-note">За выбранный период нет сохранённых P-State наблюдений.</p>
        <div v-else class="pstate-history-scroll"><table><thead><tr><th>Время интервала</th><th>Опросов</th><th>Наблюдавшиеся состояния</th></tr></thead><tbody>
          <tr v-for="bucket in pstateBuckets" :key="bucket.sampledAt"><td>{{ dateTime(bucket.sampledAt) }}</td><td>{{ bucket.total.toLocaleString('ru-RU') }}</td><td><span v-for="state in bucket.states" :key="state.name" class="state-pill">{{ state.name }} · {{ state.count.toLocaleString('ru-RU') }} ({{ state.percent }}%)</span></td></tr>
        </tbody></table></div>
      </article>
      </section>

      <section v-if="activeTab === 'processes'" id="gpu-panel-processes" class="detail-tab-panel" role="tabpanel" aria-labelledby="gpu-tab-processes">
      <div class="section-heading"><div><h2>История процессов GPU</h2><p>Идентификация учитывает UUID карты, boot ID и начало процесса; аргументы команд не собираются.</p></div></div>
      <div class="process-toolbar surface">
        <label for="process-state">Показывать</label>
        <select id="process-state" v-model="processState" @change="loadProcesses"><option value="active">Активные на GPU</option><option value="completed">Завершённые наблюдения</option><option value="all">Все процессы</option></select>
        <span>{{ processes.length }} записей</span>
      </div>
      <p class="process-caveat" role="note">«Завершено наблюдение» означает, что процесс больше не появлялся в снимках GPU. Время последнего наблюдения не подтверждает точное завершение процесса в ОС.</p>
      <div v-if="processError" class="alert alert-error" role="alert"><TriangleAlert :size="17" />{{ processError }}</div>
      <div v-else-if="!processes.length" class="surface process-empty">За выбранным состоянием процессов пока нет сохранённых наблюдений.</div>
      <div v-else class="process-list">
        <article v-for="process in processes" :key="process.id" class="surface process-card" :class="{ 'process-selected': selectedProcess?.id === process.id }">
          <div class="process-title"><div><strong>{{ process.process_name || 'Неизвестный процесс' }}</strong><span>PID {{ process.pid }} · {{ workloadLabel(process.workload_type) }}</span></div><span class="process-state-pill" :class="process.ended_observed_at ? 'process-ended' : 'process-active'">{{ process.ended_observed_at ? 'Завершено наблюдение' : 'Активен на GPU' }}</span></div>
          <dl class="process-details"><div><dt>Пиковая VRAM</dt><dd>{{ bytes(process.peak_vram_bytes) }}</dd></div><div><dt>Первое наблюдение</dt><dd>{{ dateTime(process.first_seen_at) }}</dd></div><div><dt>Последнее наблюдение</dt><dd>{{ dateTime(process.ended_observed_at || process.last_seen_at) }}</dd></div><div><dt>Наблюдаемое время на GPU</dt><dd>{{ processDuration(process) }}</dd></div><div><dt>Последний SM-сэмпл</dt><dd>{{ metric(process.last_gpu_utilization_percent, '%') }}</dd><small>{{ process.last_gpu_sampled_at ? dateTime(process.last_gpu_sampled_at) : 'Измерение недоступно' }}</small></div><div><dt>Сервис</dt><dd>{{ process.service_unit || 'Не определён' }}</dd></div><div><dt>Модель в последнем GPU-снимке</dt><dd>{{ process.last_model_id || 'Не подтверждена' }}</dd><small>Показывается только при одном загруженном model_id в близком снимке маршрутизатора.</small></div></dl>
          <p class="process-caveat">{{ process.identity_confident ? 'Идентификатор PID подтверждён по boot ID и start ticks; время наблюдения на GPU измеряется отдельно.' : 'Время работы известно только от первого до последнего наблюдения GPU; это не точное время запуска/завершения процесса в ОС.' }}</p>
          <button class="button button-secondary process-action" :disabled="processLoadingId === process.id" @click="toggleProcessHistory(process)">{{ selectedProcess?.id === process.id ? 'Скрыть графики процесса' : 'Показать графики процесса' }}</button>
          <div v-if="selectedProcess?.id === process.id">
            <div class="process-chart-grid"><TelemetryLineChart title="VRAM процесса" subtitle="Снимки процесса на этой GPU; период дискретизации около 10 секунд" :series="processSeries('used_vram_bytes', 'VRAM', '#8b5cc7', 1024 ** 3)" unit="ГиБ" :min="0" :expected-interval-seconds="10" /><TelemetryLineChart title="Утилизация SM процесса" subtitle="nvidia-smi pmon: среднее за цикл выборки; «—» означает, что драйвер не предоставил значение" :series="processSeries('gpu_utilization_percent', 'SM', '#4e9a80')" unit="%" :min="0" :max="100" :expected-interval-seconds="10" /></div>
            <article class="surface process-model-history"><div><h3>Модель по снимкам маршрутизатора</h3><p>Показаны наблюдавшиеся интервалы. Неизвестные значения и пробелы не заменяются предположением.</p></div>
              <div v-if="!processModelTimeline.length" class="availability-note">За этот период модель не удалось связать с GPU-процессом.</div>
              <div v-else><div class="process-model-mobile"><article v-for="(segment, index) in processModelTimeline" :key="`${segment.first_at}:${index}`" class="process-model-mobile-card"><strong>{{ segment.model_id || 'Не подтверждена' }}</strong><span>С {{ dateTime(segment.first_at) }}</span><span>По {{ dateTime(segment.last_at) }}</span><span>Подтверждённых снимков: {{ segment.samples }}</span></article></div>
                <div class="process-model-scroll"><table><thead><tr><th>Модель</th><th>Начало наблюдений</th><th>Последнее наблюдение</th><th>Снимков</th></tr></thead><tbody><tr v-for="(segment, index) in processModelTimeline" :key="`${segment.first_at}:${index}`"><td>{{ segment.model_id || 'Не подтверждена' }}</td><td>{{ dateTime(segment.first_at) }}</td><td>{{ dateTime(segment.last_at) }}</td><td>{{ segment.samples }}</td></tr></tbody></table></div>
              </div>
            </article>
          </div>
        </article>
      </div>
      </section>

      <section v-if="activeTab === 'models'" id="gpu-panel-models" class="detail-tab-panel" role="tabpanel" aria-labelledby="gpu-tab-models">
        <div class="section-heading"><div><h2>Модели</h2><p>Связь workload с конкретной картой показывается только при наличии подтверждённого источника.</p></div></div>
        <div class="surface availability-note"><strong>Распределение моделей по этой GPU не подтверждено.</strong><p>Текущая телеметрия не содержит достоверного соответствия между слоями модели и отдельными GPU. Используйте раздел «Модели» для конфигурации сервера и эту страницу для фактической нагрузки карты.</p></div>
      </section>

      <section v-if="activeTab === 'history'" id="gpu-panel-history" class="detail-tab-panel" role="tabpanel" aria-labelledby="gpu-tab-history">
        <div class="section-heading"><div><h2>Сводка за период</h2><p>Минимум, среднее и максимум вычисляются по сохранённым точкам и экстремумам агрегированных данных. Время пика — интервал, содержащий максимум.</p></div></div>
        <div v-if="historyAggregation === 'raw' && history.length > 1" class="duration-panel surface">
          <div class="duration-heading"><div><h3>Наблюдаемая длительность состояний</h3><p>Пороги температуры берутся из действующего правила оповещений.</p></div><span class="duration-coverage">{{ durationSummary.measuredIntervals }} интервалов · GPU {{ formatDuration(durationSummary.utilizationObservedSeconds) }} · температура {{ formatDuration(durationSummary.temperatureObservedSeconds) }}</span></div>
          <div class="duration-grid">
            <article><span>Активность GPU · ≥1%</span><strong>{{ formatDuration(durationSummary.activeSeconds) }}</strong><small>измеренное время простоя: {{ formatDuration(durationSummary.idleSeconds) }}</small></article>
            <article><span>Температура ≥ {{ formatThreshold(thermalThresholds.warning) }}</span><strong>{{ formatDuration(durationSummary.warningSeconds) }}</strong><small>по порогу предупреждения</small></article>
            <article><span>Температура ≥ {{ formatThreshold(thermalThresholds.critical) }}</span><strong>{{ formatDuration(durationSummary.criticalSeconds) }}</strong><small>по критическому порогу</small></article>
          </div>
          <p class="history-caveat">Интервал засчитывается только между соседними raw-снимками с промежутком не больше 1,75 шага источника; состояние удерживается по предыдущему снимку. Пропуски и время после последнего снимка не учитываются. Это оценка по дискретным измерениям, не точная непрерывная длительность.</p>
        </div>
        <p v-else-if="historyAggregation === 'rollup'" class="surface availability-note duration-unavailable"><strong>Длительность состояний не вычисляется по агрегированным данным.</strong><span>Среднее, минимум и максимум интервала не показывают, сколько времени карта провела в каждом состоянии. Выберите период с исходными измерениями.</span></p>
        <div class="surface comparison-scroll"><table class="history-stats-table"><thead><tr><th>Метрика</th><th>Сейчас</th><th>Мин.</th><th>Среднее</th><th>Макс.</th><th>Пик замечен</th></tr></thead><tbody><tr v-for="row in historyMetricRows" :key="row.key"><th scope="row">{{ row.label }}</th><td>{{ row.current }}</td><td>{{ row.min }}</td><td>{{ row.avg }}</td><td>{{ row.max }}</td><td>{{ row.peakAt }}</td></tr></tbody></table></div>
        <p class="history-caveat">Период включает {{ history.length }} сохранённых строк. Max-time отражает интервал измерения, а не точное аппаратное событие.</p>
      </section>

      <section v-if="activeTab === 'errors'" id="gpu-panel-errors" class="detail-tab-panel" role="tabpanel" aria-labelledby="gpu-tab-errors">
        <div class="section-heading"><div><h2>Ошибки и события</h2><p>На этой странице доступны только события, достоверно связанные с UUID или PCI BDF карты.</p></div></div>
        <div class="surface event-source-note"><span>Источник: нормализованные Xid/AER события ядра · период совпадает с фильтром истории · BDF этой карты: <strong>{{ gpu.pci_bus_id || 'недоступен' }}</strong></span><button type="button" class="button button-secondary" :disabled="gpuEventsLoading" @click="loadGpuEvents(true)">Обновить</button></div>
        <div v-if="gpuEventsLoading" class="surface process-empty">Загружаю безопасные события ядра…</div>
        <div v-else-if="gpuEventsError" class="alert alert-error" role="alert"><TriangleAlert :size="17" />{{ gpuEventsError }}</div>
        <div v-else-if="!gpu.pci_bus_id" class="surface availability-note"><strong>PCI BDF этой карты недоступен.</strong><p>События ядра нельзя безопасно отнести к конкретной карте без адреса PCIe.</p></div>
        <div v-else-if="gpuEvents.length" class="gpu-event-list">
          <article v-for="event in gpuEvents" :key="`${event.event_code}:${event.occurred_at}`" class="surface gpu-event-card">
            <span class="event-severity" :class="`severity-${event.severity}`"><span class="severity-dot" />{{ severityLabel(event.severity) }}</span>
            <div class="gpu-event-copy"><strong>{{ event.event_code }}</strong><p>{{ event.message }}</p><small>{{ dateTime(event.occurred_at) }} · замечено {{ dateTime(event.observed_at) }}</small></div>
          </article>
          <p v-if="gpuEvents.length >= 500" class="history-caveat">Показаны первые 500 совпавших событий; уменьшите период, чтобы сузить список.</p>
        </div>
        <div v-else class="surface process-empty">За выбранный период событий Xid/AER на PCI BDF этой GPU не найдено.</div>
      </section>

      <section v-if="activeTab === 'technical'" id="gpu-panel-technical" class="detail-tab-panel" role="tabpanel" aria-labelledby="gpu-tab-technical">
      <div class="section-heading"><div><h2>Технические данные</h2><p>Инвентарные сведения получены от Host Agent и базы телеметрии.</p></div></div>
      <div class="technical-grid surface">
        <div><span>Модель</span><strong>{{ gpu.name || 'Недоступна' }}</strong></div><div><span>GPU index</span><strong>{{ gpu.gpu_index ?? 'Недоступен' }}</strong></div>
        <div><span>UUID</span><strong class="mono">{{ gpu.gpu_uuid }}</strong></div><div><span>PCI Bus ID</span><strong>{{ gpu.pci_bus_id || 'Недоступен' }}</strong></div>
        <div><span>Драйвер</span><strong>{{ gpu.driver_version || 'Недоступен' }}</strong></div><div><span>Compute Capability</span><strong>{{ gpu.compute_capability || 'Недоступна' }}</strong></div>
        <div><span>VBIOS</span><strong>{{ gpu.vbios_version || 'Источник не сообщил' }}</strong></div><div><span>Время последнего измерения</span><strong>{{ updatedAt ? formatDateTime(updatedAt) : 'Недоступно' }}</strong></div>
      </div>
      </section>
    </template>
  </section>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { RouterLink, useRoute } from 'vue-router';
import { Activity, Database, RefreshCw, Thermometer, TriangleAlert, Zap } from 'lucide-vue-next';
import api, { type GpuProcessLifecycle, type JournalEvent, type TelemetryHistoryPoint } from '@/api/api';
import { formatDateTime, formatTime } from '@/utils/timezone.mjs';
import TelemetryLineChart, { type TelemetryChartSeries } from '@/components/TelemetryLineChart.vue';
import TelemetryPeriodControl from '@/components/TelemetryPeriodControl.vue';
import { resolveTelemetryPeriod } from '@/utils/telemetryPeriod';
import { getMonitorRefreshMs } from '@/utils/preferences';
import { buildGpuPstateHistory } from '@/utils/gpuPstateHistory.mjs';
import { summarizeGpuObservedDurations } from '@/utils/gpuObservedDurations.mjs';
import { observedGpuProcessDurationSeconds } from '@/utils/gpuProcessDuration.mjs';
import { selectTelemetryChartEvents } from '@/utils/telemetryChartEvents.mjs';
import { buildGpuProcessModelTimeline } from '@/utils/gpuProcessModelTimeline.mjs';
import { mergeTelemetryHistoryRows, nextTelemetryHistoryFrom } from '@/utils/incrementalTelemetryHistory.mjs';

interface GpuSnapshot extends Record<string, any> { gpu_uuid: string; gpu_index?: number; name?: string; gpu_name?: string; }
const route = useRoute();
const uuid = String(route.params.uuid ?? '');
const loading = ref(true);
const errorMessage = ref('');
const gpu = ref<GpuSnapshot | null>(null);
const history = ref<TelemetryHistoryPoint[]>([]);
const processes = ref<GpuProcessLifecycle[]>([]);
const gpuEvents = ref<JournalEvent[]>([]);
const gpuEventsLoading = ref(false);
const gpuEventsError = ref('');
const processHistory = ref<TelemetryHistoryPoint[]>([]);
const processModelTimeline = computed(() => buildGpuProcessModelTimeline(processHistory.value));
const selectedProcess = ref<GpuProcessLifecycle | null>(null);
const processState = ref<'active' | 'completed' | 'all'>('active');
const processLoadingId = ref<number | null>(null);
const processError = ref('');
const updatedAt = ref<Date | null>(null);
const period = ref(localStorage.getItem('telemetry_history_period') || '30m');
const range = ref(resolveTelemetryPeriod(period.value));
const activeTab = ref('overview');
const detailTabs = [
  { id: 'overview', label: 'Обзор' }, { id: 'performance', label: 'Производительность' }, { id: 'thermals', label: 'Температуры' },
  { id: 'memory', label: 'Видеопамять' }, { id: 'power', label: 'Энергопотребление' }, { id: 'pcie', label: 'PCIe' },
  { id: 'processes', label: 'Процессы' }, { id: 'models', label: 'Модели' }, { id: 'history', label: 'История' },
  { id: 'errors', label: 'Ошибки и события' }, { id: 'technical', label: 'Технические данные' },
];
const resolutionSeconds = ref(5);
const historyAggregation = ref<'raw' | 'rollup'>('raw');
const thermalThresholds = ref<{ warning: number | null; critical: number | null }>({ warning: null, critical: null });
const pstateBuckets = computed(() => buildGpuPstateHistory(history.value));
const gpuChartEvents = computed(() => selectTelemetryChartEvents(gpuEvents.value, range.value.from, range.value.to, 8));
const durationSummary = computed(() => summarizeGpuObservedDurations(history.value, resolutionSeconds.value, thermalThresholds.value));
let timer: ReturnType<typeof setInterval> | undefined;
let lastGpuEventRequestAt = 0;
let lastGpuEventRangeKey = '';

const resolutionLabel = computed(() => resolutionSeconds.value < 60 ? '5 секунд' : resolutionSeconds.value < 3600 ? `${resolutionSeconds.value / 60} мин.` : resolutionSeconds.value < 86400 ? `${resolutionSeconds.value / 3600} ч.` : `${resolutionSeconds.value / 86400} дн.`);
const linkText = computed(() => gpu.value?.pcie_generation_current == null ? 'нет данных' : `Gen${gpu.value.pcie_generation_current} ×${gpu.value.pcie_width_current ?? '?'}`);
const temperatureTone = computed(() => {
  const temperature = asNumber(gpu.value?.temperature_c);
  if (temperature == null || (thermalThresholds.value.warning == null && thermalThresholds.value.critical == null)) return 'state-unknown';
  return thermalThresholds.value.critical != null && temperature >= thermalThresholds.value.critical ? 'state-critical'
    : thermalThresholds.value.warning != null && temperature >= thermalThresholds.value.warning ? 'state-warning' : 'state-good';
});
const counterStatus = computed(() => gpu.value?.pcie_rx_bytes_total == null && gpu.value?.pcie_tx_bytes_total == null ? 'Недоступны: Host Agent/драйвер не передал счётчики' : 'Счётчики сохранены');
const historyMetricRows = computed(() => [
  { key: 'gpu', label: 'Загрузка GPU', field: 'gpu_utilization_percent', suffix: '%' },
  { key: 'memory', label: 'Занятая VRAM', field: 'memory_used_bytes', bytes: true },
  { key: 'temperature', label: 'Температура ядра', field: 'temperature_c', suffix: ' °C' },
  { key: 'power', label: 'Мощность GPU', field: 'power_usage_watts', suffix: ' Вт' },
].map((item) => {
  const values = stats(item.field);
  const format = (value: number | null): string => item.bytes ? bytes(value) : metric(value, item.suffix);
  return { key: item.key, label: item.label, current: format(asNumber(gpu.value?.[item.field]) ?? null), min: format(values.min), avg: format(values.avg), max: format(values.max), peakAt: values.peakAt ? dateTime(values.peakAt) : '—' };
}));

function metric(value: unknown, suffix = ''): string { const n = asNumber(value); return n == null ? '—' : `${n.toLocaleString('ru-RU', { maximumFractionDigits: 1 })}${suffix}`; }
function formatDuration(seconds: number | null): string {
  if (seconds == null) return 'недоступно';
  const total = Math.max(0, Math.floor(seconds));
  const hours = Math.floor(total / 3600);
  const minutes = Math.floor((total % 3600) / 60);
  const remainder = total % 60;
  if (hours) return `${hours} ч ${minutes} мин`;
  if (minutes) return `${minutes} мин ${remainder} с`;
  return `${remainder} с`;
}
function formatThreshold(value: number | null): string { return value == null ? 'недоступен' : `${metric(value)} °C`; }
async function loadThermalThresholds(): Promise<void> {
  try {
    const response = await api.telemetry.alerts();
    const rule = response.data.data.rules.find((item) => item.key === 'gpu_temperature' && item.supported && item.enabled);
    thermalThresholds.value = { warning: asNumber(rule?.warning_threshold), critical: asNumber(rule?.critical_threshold) };
  } catch (error) {
    console.error('Не удалось получить температурные пороги для GPU summary:', error);
    thermalThresholds.value = { warning: null, critical: null };
  }
}
function selectTab(id: string): void {
  activeTab.value = id;
  if (id === 'errors') void loadGpuEvents();
}
function focusTab(index: number): void {
  const next = (index + detailTabs.length) % detailTabs.length;
  selectTab(detailTabs[next].id);
  document.getElementById(`gpu-tab-${detailTabs[next].id}`)?.focus();
}
function canonicalBdf(value: string): string {
  const match = value.trim().toLowerCase().match(/^([0-9a-f]+):([0-9a-f]{2}):([0-9a-f]{2})\.([0-7])$/);
  return match ? `${Number.parseInt(match[1], 16).toString(16).padStart(4, '0')}:${match[2]}:${match[3]}.${match[4]}` : '';
}
function eventBdf(eventCode: string): string {
  const match = eventCode.match(/@([0-9a-f]+:[0-9a-f]{2}:[0-9a-f]{2}\.[0-7])$/i);
  return match ? canonicalBdf(match[1]) : '';
}
function severityLabel(value: string): string { return value === 'critical' ? 'Критическое' : value === 'error' ? 'Ошибка' : value === 'warning' ? 'Предупреждение' : value; }
function workloadLabel(value: string | null | undefined): string {
  return ({ llm: 'LLM', image_generation: 'Генерация изображений', vision: 'Vision', system: 'Системная нагрузка', unknown: 'Тип не определён' } as Record<string, string>)[value || 'unknown'] || 'Тип не определён';
}
function processDuration(process: GpuProcessLifecycle): string {
  const seconds = observedGpuProcessDurationSeconds(process);
  return seconds == null ? 'Недоступно' : formatDuration(seconds);
}
async function loadGpuEvents(force = false): Promise<void> {
  if (!gpu.value?.pci_bus_id || gpuEventsLoading.value) return;
  const rangeKey = period.value === 'live' ? 'live' : `${range.value.from.toISOString()}|${range.value.to.toISOString()}`;
  const now = Date.now();
  if (!force && rangeKey === lastGpuEventRangeKey && now - lastGpuEventRequestAt < 30_000) return;
  lastGpuEventRangeKey = rangeKey;
  lastGpuEventRequestAt = now;
  gpuEventsLoading.value = true;
  try {
    const response = await api.telemetry.journalEvents({ from: range.value.from.toISOString(), to: range.value.to.toISOString(), unit: 'kernel', limit: 500 });
    const bdf = canonicalBdf(gpu.value.pci_bus_id);
    gpuEvents.value = (response.data.data ?? []).filter((event) => ['nvidia.xid.', 'pcie.aer.'].some((prefix) => event.event_code.startsWith(prefix)) && eventBdf(event.event_code) === bdf);
    gpuEventsError.value = '';
  } catch (error) {
    console.error('Ошибка чтения безопасных GPU kernel events:', error);
    gpuEventsError.value = 'Не удалось получить события ядра для выбранного периода.';
  } finally { gpuEventsLoading.value = false; }
}
function sensorValue(value: unknown): string { return asNumber(value) == null ? 'Недоступно: источник не передал значение' : `${metric(value)} °C`; }
function bytes(value: unknown): string { const n = asNumber(value); return n == null ? '—' : `${(n / 1024 ** 3).toFixed(2)} ГиБ`; }
function asNumber(value: unknown): number | null { if (value == null || value === 'N/A') return null; const parsed = Number(value); return Number.isFinite(parsed) ? parsed : null; }
function stats(field: string): { min: number | null; max: number | null; avg: number | null; peakAt: string | null } {
  const rows = history.value.map(row => ({ point: asNumber(row[field]), min: asNumber(row[`${field}_min`]), max: asNumber(row[`${field}_max`]), count: asNumber(row.sample_count) ?? 1, at: row.sampled_at })).filter(item => item.point != null);
  if (!rows.length) return { min: null, max: null, avg: null, peakAt: null };
  let min = Infinity; let max = -Infinity; let sum = 0; let count = 0; let peakAt: string | null = null;
  for (const row of rows) {
    min = Math.min(min, row.min ?? row.point!); const rowMax = row.max ?? row.point!;
    if (rowMax > max) { max = rowMax; peakAt = row.at; }
    sum += row.point! * row.count; count += row.count;
  }
  return { min, max, avg: count ? sum / count : null, peakAt };
}
function periodStats(field: string): string { const value = stats(field); return `среднее ${metric(value.avg, '%')} · максимум ${metric(value.max, '%')}`; }
function series(field: string, name: string, color: string, _unit: string, divisor = 1): TelemetryChartSeries[] {
  return [{ name, color, values: history.value.map(row => [row.sampled_at, asNumber(row[field]) == null ? null : asNumber(row[field])! / divisor] as [string, number | null]) }];
}
function dateTime(value: string | null): string {
  if (!value) return 'Недоступно';
  const iso = value.includes('T') ? value : value.replace(' ', 'T');
  return formatDateTime(/[zZ]|[+-]\d\d:\d\d$/.test(iso) ? iso : `${iso}Z`);
}
function processSeries(field: string, name: string, color: string, divisor = 1): TelemetryChartSeries[] {
  return [{ name, color, values: processHistory.value.map(row => [row.sampled_at, asNumber(row[field]) == null ? null : asNumber(row[field])! / divisor] as [string, number | null]) }];
}
async function loadProcesses(): Promise<void> {
  try {
    const response = await api.telemetry.gpuProcesses(uuid, processState.value, 50);
    processes.value = response.data.data ?? [];
    processError.value = '';
    if (selectedProcess.value && !processes.value.some(item => item.id === selectedProcess.value?.id)) {
      selectedProcess.value = null; processHistory.value = [];
    }
  } catch (error) {
    console.error('Ошибка загрузки истории процессов GPU:', error);
    processError.value = 'Не удалось получить историю процессов для этой GPU.';
  }
}
async function toggleProcessHistory(process: GpuProcessLifecycle): Promise<void> {
  if (selectedProcess.value?.id === process.id) { selectedProcess.value = null; processHistory.value = []; return; }
  processLoadingId.value = process.id;
  try {
    const from = new Date(process.first_seen_at.includes('T') ? process.first_seen_at : `${process.first_seen_at.replace(' ', 'T')}Z`);
    const observedEnd = process.ended_observed_at || process.last_seen_at;
    const to = new Date(observedEnd.includes('T') ? observedEnd : `${observedEnd.replace(' ', 'T')}Z`);
    const response = await api.telemetry.gpuProcessHistory(process.id, from.toISOString(), to.toISOString());
    selectedProcess.value = process;
    processHistory.value = response.data.data ?? [];
    processError.value = '';
  } catch (error) {
    console.error('Ошибка загрузки истории VRAM процесса:', error);
    processError.value = 'Не удалось загрузить сохранённые измерения процесса.';
  } finally { processLoadingId.value = null; }
}
async function loadCurrent(): Promise<void> {
  const response = await api.telemetry.latest();
  const data = response.data.data;
  const found = (data?.gpus ?? []).find((item: GpuSnapshot) => item.gpu_uuid === uuid);
  if (found) { gpu.value = found; updatedAt.value = found.sampled_at ? new Date(`${found.sampled_at}Z`) : new Date(); }
}
async function loadHistory(nextRange = range.value, incremental = false): Promise<void> {
  loading.value = true; range.value = nextRange;
  try {
    const historyFrom = incremental ? nextTelemetryHistoryFrom(history.value, nextRange.from) ?? nextRange.from : nextRange.from;
    const [, rows] = await Promise.all([loadCurrent(), api.telemetry.oneGpuHistory(uuid, historyFrom.toISOString(), nextRange.to.toISOString(), 2000)]);
    const incoming = rows.data.data ?? [];
    history.value = incremental ? mergeTelemetryHistoryRows(history.value, incoming, nextRange.from) : incoming;
    resolutionSeconds.value = rows.data.meta?.resolution_seconds ?? 5;
    historyAggregation.value = rows.data.meta?.aggregation === 'rollup' ? 'rollup' : 'raw';
    if (!history.value.length && gpu.value == null) errorMessage.value = 'Нет текущего снимка этой GPU. Исторический запрос не содержит измерений за выбранный период.';
    else errorMessage.value = '';
  } catch (error) {
    console.error('Ошибка загрузки истории GPU:', error);
    errorMessage.value = 'Не удалось получить историю GPU. Проверьте авторизацию и соединение с сервером.';
  } finally { loading.value = false; void loadGpuEvents(); }
}
async function refreshLive(): Promise<void> {
  try { if (activeTab.value === 'processes') await loadProcesses(); if (period.value === 'live') await loadHistory(resolveTelemetryPeriod('live'), true); else await loadCurrent(); }
  catch { /* Stale UI remains visible with the last successful observation. */ }
}

onMounted(() => { void loadHistory(range.value); void loadProcesses(); void loadThermalThresholds(); timer = setInterval(() => { if (period.value === 'live') void refreshLive(); else { void loadCurrent(); if (activeTab.value === 'processes') void loadProcesses(); } }, getMonitorRefreshMs()); });
onUnmounted(() => { if (timer) clearInterval(timer); });
</script>

<style scoped>
.back-link { color: var(--primary); }
.detail-status-row { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 0 0 16px; }
.gpu-index-pill, .state-pill { display: inline-flex; min-height: 31px; align-items: center; padding: 0 11px; color: #4b5870; background: var(--surface); border: 1px solid var(--line); border-radius: 999px; font-size: 11px; font-weight: 650; }
.state-good { color: #166534; background: #eaf8ef; border-color: #ccebd5; }.state-warning { color: #9a5708; background: #fff5e8; border-color: #f3ddbd; }.state-critical { color: #a5241a; background: #fff0ee; border-color: #f1d0ca; }.state-unknown { color: #59677d; background: #f2f4f7; border-color: var(--line); }
.detail-metric-grid { display: grid; grid-template-columns: repeat(4,minmax(0,1fr)); gap: 12px; margin-bottom: 20px; }
.detail-tabs { display: flex; gap: 7px; overflow-x: auto; margin: 18px 0 12px; padding: 5px 0 9px; scrollbar-width: thin; }
.detail-tabs button { flex: 0 0 auto; min-height: 36px; padding: 8px 11px; color: #5d6980; background: var(--surface); border: 1px solid var(--line); border-radius: 999px; font: inherit; font-size: 10px; cursor: pointer; }
.detail-tabs button[aria-selected="true"] { color: var(--primary); background: color-mix(in srgb,var(--primary) 8%,var(--surface)); border-color: var(--primary); font-weight: 700; }
.detail-tabs button:focus-visible { outline: 2px solid var(--primary); outline-offset: 2px; }
.availability-note { padding: 18px; color: var(--ink); font-size: 12px; line-height: 1.55; }
.availability-note p { margin: 7px 0 0; color: var(--muted); }
.event-source-note { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 10px; padding: 11px 14px; color: var(--muted); font-size: 10px; }
.event-source-note strong { color: var(--ink); font-family: ui-monospace, SFMono-Regular, Menlo, monospace; }
.gpu-event-list { display: grid; gap: 9px; }
.gpu-event-card { display: grid; grid-template-columns: 140px minmax(0,1fr); align-items: start; gap: 14px; padding: 13px 15px; }
.gpu-event-copy { min-width: 0; }
.gpu-event-copy strong { color: var(--ink); font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 11px; overflow-wrap: anywhere; }
.gpu-event-copy p { margin: 5px 0; color: var(--muted); font-size: 11px; line-height: 1.45; }
.gpu-event-copy small { color: var(--muted); font-size: 9px; }
.history-stats-table { width: 100%; min-width: 720px; border-collapse: collapse; }
.history-stats-table th,.history-stats-table td { padding: 11px 12px; border-bottom: 1px solid var(--line); font-size: 11px; text-align: left; white-space: nowrap; }
.history-stats-table thead th { color: var(--muted); background: var(--surface-muted, #f7f8fb); }
.history-stats-table tbody th { color: var(--ink); font-weight: 600; }
.history-caveat { margin: 8px 0 0; color: var(--muted); font-size: 10px; }
.duration-panel { margin-bottom: 12px; padding: 16px; }
.duration-heading { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: flex-start; gap: 8px 16px; margin-bottom: 12px; }
.duration-heading h3 { margin: 0; color: var(--ink); font-size: 13px; }
.duration-heading p,.duration-coverage { margin: 5px 0 0; color: var(--muted); font-size: 10px; }
.duration-coverage { text-align: right; }
.duration-grid { display: grid; grid-template-columns: repeat(3,minmax(0,1fr)); gap: 9px; }
.duration-grid article { display: grid; gap: 6px; min-width: 0; padding: 12px; border: 1px solid var(--line); border-radius: 10px; background: var(--surface-muted, #f7f8fb); }
.duration-grid article span,.duration-grid article small { color: var(--muted); font-size: 10px; }
.duration-grid article strong { color: var(--ink); font-size: 18px; font-variant-numeric: tabular-nums; }
.duration-unavailable { display: grid; gap: 4px; margin-bottom: 12px; }
.duration-unavailable span { color: var(--muted); font-size: 11px; }
.detail-chart-grid { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 14px; }
.pstate-history { margin-top: 14px; padding: 18px; }.pstate-history h3 { margin: 0 0 5px; }.pstate-history p { color: var(--muted); font-size: 12px; }.pstate-history-scroll { overflow-x: auto; }.pstate-history table { width: 100%; border-collapse: collapse; }.pstate-history th,.pstate-history td { padding: 9px; border-bottom: 1px solid var(--line); text-align: left; vertical-align: top; }.pstate-history td:last-child { display: flex; flex-wrap: wrap; gap: 5px; }
.sensor-card { min-width: 0; padding: 18px 20px; }.sensor-card h3 { margin: 0 0 12px; font-size: 14px; }
.sensor-card dl { display: grid; gap: 0; margin: 0; }.sensor-card dl > div { display: flex; justify-content: space-between; gap: 14px; padding: 11px 0; border-top: 1px solid var(--line); font-size: 11px; }
.sensor-card dt { color: var(--muted); }.sensor-card dd { margin: 0; color: var(--ink); font-weight: 600; text-align: right; overflow-wrap: anywhere; }
.history-meta { display: flex; flex-wrap: wrap; gap: 8px 20px; margin: -4px 0 12px; padding: 11px 14px; color: var(--muted); font-size: 10px; }
.technical-grid { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 0 18px; padding: 8px 18px; }.technical-grid > div { display: grid; gap: 5px; padding: 12px 0; border-bottom: 1px solid var(--line); }.technical-grid span { color: var(--muted); font-size: 10px; }.technical-grid strong { font-size: 11px; overflow-wrap: anywhere; }
.process-toolbar { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin-bottom: 12px; padding: 11px 14px; color: var(--muted); font-size: 11px; }.process-toolbar select { min-height: 34px; padding: 0 9px; color: var(--ink); background: var(--surface); border: 1px solid var(--line); border-radius: 8px; }.process-toolbar > span { margin-left: auto; }
.process-list { display: grid; gap: 10px; }.process-card { padding: 16px; }.process-selected { border-color: #9c93f5; box-shadow: 0 0 0 2px rgba(99,102,241,.08); }.process-title { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; }.process-title > div { display: grid; gap: 4px; min-width: 0; }.process-title strong { overflow-wrap: anywhere; font-size: 12px; }.process-title span { color: var(--muted); font-size: 10px; }.process-state-pill { flex: 0 0 auto; padding: 5px 8px; border-radius: 999px; font-size: 9px !important; font-weight: 700; }.process-active { color: #17613a !important; background: #eaf8ef; }.process-ended { color: #5e6a80 !important; background: #f0f3f7; }.process-details { display: grid; grid-template-columns: repeat(4,minmax(0,1fr)); gap: 12px; margin: 14px 0 0; }.process-details dt { margin-bottom: 4px; color: var(--muted); font-size: 9px; }.process-details dd { margin: 0; color: var(--ink); font-size: 10px; font-weight: 600; overflow-wrap: anywhere; }.process-caveat { margin: 11px 0; color: var(--muted); font-size: 10px; line-height: 1.5; }.process-action { min-height: 34px; padding: 0 11px; font-size: 10px; }.process-chart-grid { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 12px; margin-top: 12px; }.process-model-history { margin-top: 12px; padding: 14px; }.process-model-history h3 { margin: 0 0 5px; font-size: 12px; }.process-model-history p { margin: 0 0 10px; color: var(--muted); font-size: 10px; line-height: 1.5; }.process-model-scroll { overflow-x: auto; }.process-model-scroll table { width: 100%; border-collapse: collapse; font-size: 10px; }.process-model-scroll th, .process-model-scroll td { padding: 8px; border-bottom: 1px solid var(--border); text-align: left; }.process-model-scroll td:first-child { overflow-wrap: anywhere; }.process-model-mobile { display: none; }.process-model-mobile-card { display: grid; gap: 6px; padding: 12px; border: 1px solid var(--border); border-radius: 10px; font-size: 10px; }.process-model-mobile-card strong { overflow-wrap: anywhere; color: var(--ink); }.process-model-mobile-card span { color: var(--muted); }.process-empty { padding: 22px; color: var(--muted); font-size: 11px; text-align: center; }
.mono { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; }
@media (max-width: 950px) { .detail-metric-grid { grid-template-columns: repeat(2,minmax(0,1fr)); } }
@media (max-width: 680px) { .detail-chart-grid, .process-chart-grid { grid-template-columns: 1fr; } .duration-grid { grid-template-columns: 1fr; }.duration-coverage { text-align: left; }.process-details { grid-template-columns: repeat(2,minmax(0,1fr)); }.process-model-scroll { display: none; }.process-model-mobile { display: grid; gap: 8px; } }
@media (max-width: 520px) { .detail-metric-grid { gap: 8px; }.detail-metric-grid .metric-card { padding: 13px; }.detail-metric-grid .metric-value { font-size: 21px; }.history-meta { display: grid; gap: 6px; }.technical-grid { grid-template-columns: 1fr; }.sensor-card { padding: 15px 13px; }.event-source-note { align-items: stretch; flex-direction: column; }.gpu-event-card { grid-template-columns: 1fr; gap: 8px; } }
</style>
