<template>
  <div v-if="authenticatedView" class="app-shell" :class="{ 'nav-open': mobileNavOpen }">
    <button class="mobile-overlay" aria-label="Закрыть меню" @click="mobileNavOpen = false" />

    <aside class="sidebar" aria-label="Основная навигация">
      <div class="brand-block">
        <div class="brand-mark" aria-hidden="true"><Sparkles :size="21" /></div>
        <div class="brand-copy">
          <strong>AlexanderPHP</strong>
          <span>AI Control Center</span>
        </div>
        <button class="icon-button sidebar-close" aria-label="Закрыть меню" @click="mobileNavOpen = false">
          <X :size="20" />
        </button>
      </div>

      <div class="sidebar-nav-scroll">
        <nav class="main-nav" aria-label="Разделы панели">
          <section v-for="group in navGroups" :key="group.label" class="nav-group" :aria-labelledby="`nav-group-${group.id}`">
            <h2 class="nav-caption" :id="`nav-group-${group.id}`">{{ group.label }}</h2>
            <div class="nav-group-links">
              <RouterLink
                v-for="item in group.items"
                :key="item.to"
                :to="item.to"
                class="nav-link"
                active-class="is-active"
                @click="mobileNavOpen = false"
              >
                <component :is="item.icon" :size="18" :stroke-width="1.8" />
                <span>{{ item.label }}</span>
              </RouterLink>
            </div>
          </section>
        </nav>
      </div>

      <div class="sidebar-footer">
        <button class="nav-link logout-link" @click="logout">
          <LogOut :size="18" :stroke-width="1.8" />
          <span>Выйти</span>
        </button>
      </div>
    </aside>

    <div class="main-column">
      <header class="topbar">
        <button class="icon-button mobile-menu" aria-label="Открыть меню" :aria-expanded="mobileNavOpen" @click="mobileNavOpen = !mobileNavOpen">
          <Menu :size="21" />
        </button>
        <div class="breadcrumb">
          <span>Панель управления</span>
          <span class="breadcrumb-separator">/</span>
          <strong>{{ pageTitle }}</strong>
        </div>
        <div class="topbar-meta">
          <span class="environment-pill">ЛОКАЛЬНО</span>
          <span class="collector-pill" :class="`collector-${collectorFreshness.state}`" role="status" aria-live="polite" :aria-label="collectorFreshness.label" :title="collectorFreshnessTitle">
            <span class="status-dot" /><span class="collector-pill-label">{{ collectorFreshness.label }}</span>
          </span>
          <div class="user-identity" :title="currentUser?.email || 'Текущий пользователь'">
            <span class="user-avatar" :aria-label="currentUser?.name || 'Текущий пользователь'">{{ userInitial }}</span>
            <span class="user-summary">
              <strong>{{ currentUser?.name || 'Пользователь' }}</strong>
              <span>{{ userRoleLabel }}</span>
            </span>
          </div>
        </div>
      </header>

      <section class="global-period-bar" aria-label="Общий период телеметрии">
        <label for="global-telemetry-period">Период панели</label>
        <select id="global-telemetry-period" v-model="globalPeriod" @change="onGlobalPeriodChange">
          <option v-for="option in telemetryPeriodOptions" :key="option[0]" :value="option[0]">{{ option[1] }}</option>
        </select>
        <template v-if="globalPeriod === 'custom'">
          <label class="global-period-date"><span>Начало</span><input v-model="globalFrom" type="datetime-local" /></label>
          <label class="global-period-date"><span>Окончание</span><input v-model="globalTo" type="datetime-local" /></label>
          <button class="button button-primary" :disabled="!validGlobalRange" @click="applyGlobalPeriod">Показать</button>
        </template>
        <span class="global-period-hint">{{ globalPeriod === 'live' ? 'Графики следуют за последними 5 минутами.' : 'Единый диапазон для исторических графиков.' }} Время: {{ timezoneLabel }}</span>
      </section>

      <main class="content-area">
        <RouterView />
      </main>
      <footer class="app-footer">
        <span>AlexanderPHP AI Control Center</span>
        <span>Локальная инфраструктура · доступна только в вашей сети</span>
      </footer>
    </div>
  </div>

  <RouterView v-else />
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { RouterLink, RouterView, useRoute, useRouter } from 'vue-router';
import { Activity, BellRing, Boxes, Cpu, Database, Gauge, HardDrive, Layers3, LogOut, Menu, MessageSquareText, ScrollText, Server, Settings, Sparkles, X, Zap } from 'lucide-vue-next';
import api from '@/api/api';
import { applyThemePreference, cachedThemePreference, themePreferenceEvent, type ThemePreference } from '@/utils/appearance.mjs';
import { applyTimezonePreference, cachedTimezonePreference, fromTimezoneDateTimeInput, timezonePreferenceEvent } from '@/utils/timezone.mjs';
import { publishSharedTelemetryPeriod, resolveTelemetryPeriod, sharedTelemetryPeriodEvent, telemetryPeriodOptions, toLocalDateTimeValue, type SharedTelemetryPeriod } from '@/utils/telemetryPeriod';
import { assessCollectorFreshness, formatFreshnessAge, type CollectorFreshness } from '@/utils/collectorFreshness.mjs';
import { clearChartSeriesPreferences } from '@/utils/chartSeriesPreferenceSync.mjs';
import { monitorRefreshIntervals, persistMonitorRefreshSeconds } from '@/utils/preferences';
import type { TelemetryStatusData, User } from '@/api/api';

const route = useRoute();
const router = useRouter();
const mobileNavOpen = ref(false);
applyThemePreference(cachedThemePreference(localStorage));
const globalPeriod = ref(localStorage.getItem('telemetry_global_period') || '30m');
const now = new Date();
const globalFrom = ref(localStorage.getItem('telemetry_global_from') ? toLocalDateTimeValue(new Date(localStorage.getItem('telemetry_global_from')!)) : toLocalDateTimeValue(new Date(now.getTime() - 60 * 60_000)));
const globalTo = ref(localStorage.getItem('telemetry_global_to') ? toLocalDateTimeValue(new Date(localStorage.getItem('telemetry_global_to')!)) : toLocalDateTimeValue(now));
const validGlobalRange = computed(() => {
  const from = fromTimezoneDateTimeInput(globalFrom.value);
  const to = fromTimezoneDateTimeInput(globalTo.value);
  return Boolean(from && to && from.getTime() < to.getTime());
});
const timezoneLabel = ref(cachedTimezonePreference(localStorage) === 'system' ? Intl.DateTimeFormat().resolvedOptions().timeZone || 'системный' : cachedTimezonePreference(localStorage));

// Route metadata is reactive; localStorage alone is not. This makes the shell appear immediately after login.
const authenticatedView = computed(() => route.meta.requiresAuth === true && Boolean(localStorage.getItem('auth_token')));
const pageTitle = computed(() => String(route.meta.title || 'Обзор'));
const collectorStatus = ref<TelemetryStatusData | null>(null);
const collectorStatusReceivedAt = ref<number | null>(null);
const collectorStatusUnavailable = ref(false);
const currentUser = ref<User | null>(null);
const userInitial = computed(() => currentUser.value?.name?.trim().charAt(0).toLocaleUpperCase() || 'П');
const userRoleLabel = computed(() => currentUser.value?.role === 'admin'
  ? 'Администратор'
  : currentUser.value?.role === 'user' ? 'Пользователь' : 'Роль не определена');
const freshnessClock = ref(Date.now());
const collectorFreshness = computed<CollectorFreshness>(() => collectorStatusReceivedAt.value === null
  ? { state: 'checking', label: 'Проверка сбора', detail: 'Получаю heartbeat коллектора и время последних сохранённых измерений.' }
  : assessCollectorFreshness(collectorStatus.value, {
    nowMs: freshnessClock.value,
    receivedAtMs: collectorStatusReceivedAt.value,
    unavailable: collectorStatusUnavailable.value,
  }));
const collectorFreshnessTitle = computed(() => {
  const freshness = collectorFreshness.value;
  const ages = freshness.heartbeatAge !== undefined
    ? ` Сигнал коллектора: ${formatFreshnessAge(freshness.heartbeatAge)}; система: ${formatFreshnessAge(freshness.sampleAges?.system)}; GPU: ${formatFreshnessAge(freshness.sampleAges?.gpu)}.`
    : '';
  return freshness.detail + ages;
});
let collectorPollTimer: ReturnType<typeof setInterval> | null = null;
let freshnessClockTimer: ReturnType<typeof setInterval> | null = null;
let collectorPollInFlight = false;
let collectorWatchGeneration = 0;
let appearanceGeneration = 0;
let periodPreferenceReady = false;
let periodPreferenceSaveTimer: ReturnType<typeof setTimeout> | null = null;

async function loadAppearance(isAuthenticated: boolean): Promise<void> {
  const generation = ++appearanceGeneration;
  if (!isAuthenticated) {
    periodPreferenceReady = false;
    if (periodPreferenceSaveTimer) clearTimeout(periodPreferenceSaveTimer);
    periodPreferenceSaveTimer = null;
    clearChartSeriesPreferences();
    localStorage.removeItem('panel_refresh_seconds');
    currentUser.value = null;
    applyThemePreference('system', document, localStorage);
    applyTimezonePreference('system', localStorage, window);
    return;
  }
  periodPreferenceReady = false;
  const [appearance, timezone, user, periodPreference, refreshPreference] = await Promise.allSettled([
    api.appearancePreferences.get(),
    api.timezonePreferences.get(),
    api.auth.me(),
    api.telemetryPeriodPreferences.get(),
    api.refreshIntervalPreferences.get(),
  ]);
  if (generation !== appearanceGeneration) return;
  if (appearance.status === 'fulfilled') applyThemePreference(appearance.value.data.data?.theme, document, localStorage);
  if (timezone.status === 'fulfilled') applyTimezonePreference(timezone.value.data.data?.timezone, localStorage, window);
  currentUser.value = user.status === 'fulfilled' ? user.value.data : null;
  const refreshSeconds = refreshPreference.status === 'fulfilled' ? Number(refreshPreference.value.data.data?.refresh_seconds) : null;
  if (monitorRefreshIntervals.includes(refreshSeconds as typeof monitorRefreshIntervals[number])) {
    persistMonitorRefreshSeconds(refreshSeconds);
  }
  const savedPeriod = periodPreference.status === 'fulfilled' ? periodPreference.value.data.data : null;
  if (savedPeriod && telemetryPeriodOptions.some(([key]) => key === savedPeriod.period)) {
    globalPeriod.value = savedPeriod.period;
    globalFrom.value = toLocalDateTimeValue(new Date(savedPeriod.from));
    globalTo.value = toLocalDateTimeValue(new Date(savedPeriod.to));
    localStorage.setItem('telemetry_global_period', savedPeriod.period);
    localStorage.setItem('telemetry_global_from', new Date(savedPeriod.from).toISOString());
    localStorage.setItem('telemetry_global_to', new Date(savedPeriod.to).toISOString());
    publishSharedTelemetryPeriod({ period: savedPeriod.period, from: new Date(savedPeriod.from), to: new Date(savedPeriod.to) });
  }
  periodPreferenceReady = true;
}

function onThemePreference(event: Event): void {
  const theme = (event as CustomEvent<ThemePreference>).detail;
  applyThemePreference(theme, document, localStorage);
}

function onTimezonePreference(event: Event): void {
  const preference = (event as CustomEvent<string>).detail;
  timezoneLabel.value = preference === 'system' ? Intl.DateTimeFormat().resolvedOptions().timeZone || 'системный' : preference;
  const from = localStorage.getItem('telemetry_global_from');
  const to = localStorage.getItem('telemetry_global_to');
  if (from && to) {
    globalFrom.value = toLocalDateTimeValue(new Date(from));
    globalTo.value = toLocalDateTimeValue(new Date(to));
  }
}

function onSystemThemeChange(): void {
  if (cachedThemePreference(localStorage) === 'system') applyThemePreference('system', document, localStorage);
}

async function pollCollectorStatus(generation: number): Promise<void> {
  if (collectorPollInFlight) return;
  collectorPollInFlight = true;
  try {
    const response = await api.telemetry.status();
    if (generation !== collectorWatchGeneration) return;
    collectorStatus.value = response.data.data ?? null;
    collectorStatusReceivedAt.value = Date.now();
    collectorStatusUnavailable.value = !response.data.success;
  } catch {
    if (generation !== collectorWatchGeneration) return;
    collectorStatusUnavailable.value = true;
  } finally {
    collectorPollInFlight = false;
  }
}

function stopCollectorPolling(): void {
  collectorWatchGeneration += 1;
  if (collectorPollTimer) clearInterval(collectorPollTimer);
  if (freshnessClockTimer) clearInterval(freshnessClockTimer);
  collectorPollTimer = null;
  freshnessClockTimer = null;
  collectorStatus.value = null;
  collectorStatusReceivedAt.value = null;
  collectorStatusUnavailable.value = false;
}

watch(authenticatedView, (isAuthenticated) => {
  void loadAppearance(isAuthenticated);
  stopCollectorPolling();
  if (!isAuthenticated) return;
  const generation = collectorWatchGeneration;
  void pollCollectorStatus(generation);
  collectorPollTimer = setInterval(() => void pollCollectorStatus(generation), 15_000);
  freshnessClockTimer = setInterval(() => { freshnessClock.value = Date.now(); }, 1_000);
}, { immediate: true });

function applyGlobalPeriod(): void {
  if (globalPeriod.value === 'custom' && !validGlobalRange.value) return;
  const range = globalPeriod.value === 'custom'
    ? resolveTelemetryPeriod('custom', globalFrom.value, globalTo.value)
    : resolveTelemetryPeriod(globalPeriod.value);
  publishSharedTelemetryPeriod(range);
}
function onGlobalPeriodChange(): void {
  if (globalPeriod.value !== 'custom') applyGlobalPeriod();
}
function onSharedPeriod(event: Event): void {
  const detail = (event as CustomEvent<SharedTelemetryPeriod>).detail;
  if (!detail || !telemetryPeriodOptions.some(([key]) => key === detail.period)) return;
  globalPeriod.value = detail.period;
  globalFrom.value = toLocalDateTimeValue(new Date(detail.from));
  globalTo.value = toLocalDateTimeValue(new Date(detail.to));
  if (!periodPreferenceReady) return;
  if (periodPreferenceSaveTimer) clearTimeout(periodPreferenceSaveTimer);
  const identity = localStorage.getItem('auth_token');
  periodPreferenceSaveTimer = setTimeout(() => {
    periodPreferenceSaveTimer = null;
    if (!identity || localStorage.getItem('auth_token') !== identity) return;
    void api.telemetryPeriodPreferences.save({ period: detail.period, from: detail.from, to: detail.to }).catch(() => undefined);
  }, 400);
}
onMounted(() => {
  window.addEventListener(themePreferenceEvent, onThemePreference);
  window.addEventListener(timezonePreferenceEvent, onTimezonePreference);
  window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', onSystemThemeChange);
  const saved = localStorage.getItem('telemetry_global_period');
  if (saved && telemetryPeriodOptions.some(([key]) => key === saved)) globalPeriod.value = saved;
  const from = localStorage.getItem('telemetry_global_from');
  const to = localStorage.getItem('telemetry_global_to');
  if (from && to) {
    globalFrom.value = toLocalDateTimeValue(new Date(from));
    globalTo.value = toLocalDateTimeValue(new Date(to));
  }
  window.addEventListener(sharedTelemetryPeriodEvent, onSharedPeriod);
});
onBeforeUnmount(() => {
  window.removeEventListener(themePreferenceEvent, onThemePreference);
  window.removeEventListener(timezonePreferenceEvent, onTimezonePreference);
  window.matchMedia('(prefers-color-scheme: dark)').removeEventListener('change', onSystemThemeChange);
  window.removeEventListener(sharedTelemetryPeriodEvent, onSharedPeriod);
  stopCollectorPolling();
});

const navGroups = [
  { id: 'monitoring', label: 'МОНИТОРИНГ', items: [
    { to: '/dashboard', label: 'Обзор', icon: Gauge },
    { to: '/system', label: 'Система', icon: Server },
    { to: '/gpu', label: 'Видеокарты', icon: Cpu },
    { to: '/energy', label: 'Энергия', icon: Zap },
    { to: '/storage', label: 'Хранилище', icon: HardDrive },
  ] },
  { id: 'ai', label: 'ИСКУССТВЕННЫЙ ИНТЕЛЛЕКТ', items: [
    { to: '/models', label: 'Модели', icon: Layers3 },
    { to: '/llm-analytics', label: 'Аналитика LLM', icon: Activity },
    { to: '/requests', label: 'Запросы к LLM', icon: MessageSquareText },
  ] },
  { id: 'infrastructure', label: 'ИНФРАСТРУКТУРА', items: [
    { to: '/services', label: 'Сервисы', icon: Activity },
    { to: '/containers', label: 'Контейнеры', icon: Boxes },
    { to: '/logs', label: 'Журналы', icon: ScrollText },
    { to: '/alerts', label: 'Оповещения', icon: BellRing },
  ] },
  { id: 'administration', label: 'АДМИНИСТРИРОВАНИЕ', items: [
    { to: '/database', label: 'База и хранение', icon: Database },
    { to: '/settings', label: 'Настройки', icon: Settings },
  ] },
];

const logout = async () => {
  try {
    await api.auth.logout();
  } catch (error) {
    console.warn('Сервер не подтвердил выход; локальная сессия всё равно будет закрыта.', error);
  } finally {
    clearChartSeriesPreferences();
    localStorage.removeItem('auth_token');
    await router.replace({ name: 'login' });
  }
};
</script>
