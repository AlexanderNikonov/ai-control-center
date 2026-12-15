<template>
  <section class="page-view">
    <header class="page-heading">
      <div class="page-heading-copy">
        <p class="eyebrow">Персонализация</p>
        <h1 class="page-title">Настройки</h1>
        <p class="page-description">Параметры отображения панели мониторинга.</p>
      </div>
    </header>

    <div v-if="errorMessage" class="alert alert-error" role="alert"><TriangleAlert :size="17" /><span>{{ errorMessage }}</span></div>
    <div v-if="successMessage" class="alert alert-success" role="status"><CircleCheck :size="17" /><span>{{ successMessage }}</span></div>

    <div class="settings-grid">
      <form class="settings-card" @submit.prevent="saveSettings">
        <h2>Обновление данных</h2>
        <p>Частота автоматического обновления показателей на страницах обзора, GPU, системы и служб.</p>
        <div class="form-field">
          <label for="refresh-interval">Интервал обновления</label>
          <select id="refresh-interval" v-model.number="refreshInterval" class="form-control" :disabled="loading">
            <option :value="5">Каждые 5 секунд</option>
            <option :value="10">Каждые 10 секунд</option>
            <option :value="15">Каждые 15 секунд</option>
            <option :value="30">Каждые 30 секунд</option>
          </select>
        </div>
        <div class="settings-actions">
          <button class="button button-primary" type="submit" :disabled="loading || saving || !dirty">
            <Save :size="15" />{{ saving ? 'Сохраняю…' : 'Сохранить' }}
          </button>
          <span v-if="!dirty && !loading" class="updated-note">Настройки сохранены</span>
        </div>
      </form>

      <form v-if="isAdmin" class="settings-card" @submit.prevent="saveCollectorSettings">
        <h2>Сбор телеметрии</h2>
        <p>Интервал сбора CPU/GPU и системных показателей. Изменение применяется collector без перезапуска, отдельно от частоты обновления интерфейса.</p>
        <div class="form-field">
          <label for="collector-interval">Интервал сбора, секунды</label>
          <input id="collector-interval" v-model.number="collectorInterval" class="form-control" type="number" min="5" max="30" step="1" :disabled="collectorLoading || collectorSaving">
        </div>
        <div class="settings-actions">
          <button class="button button-primary" type="submit" :disabled="collectorLoading || collectorSaving || !collectorDirty">
            <Save :size="15" />{{ collectorSaving ? 'Сохраняю…' : 'Сохранить' }}
          </button>
          <span v-if="!collectorDirty && !collectorLoading" class="updated-note">Текущий интервал: {{ savedCollectorInterval }} с</span>
        </div>
        <p v-if="collectorError" class="settings-inline-error" role="alert">{{ collectorError }}</p>
      </form>

      <form class="settings-card" @submit.prevent="saveAppearance">
        <h2>Оформление</h2>
        <p>Тема применяется ко всем разделам панели и сохраняется отдельно для вашей учётной записи.</p>
        <div class="form-field">
          <label for="appearance-theme">Тема интерфейса</label>
          <select id="appearance-theme" v-model="theme" class="form-control" :disabled="appearanceLoading || appearanceSaving">
            <option value="system">Как в системе</option>
            <option value="light">Светлая</option>
            <option value="dark">Тёмная</option>
          </select>
        </div>
        <div class="settings-actions">
          <button class="button button-primary" type="submit" :disabled="appearanceLoading || appearanceSaving || theme === savedTheme">
            <Save :size="15" />{{ appearanceSaving ? 'Сохраняю…' : 'Сохранить тему' }}
          </button>
          <span v-if="theme === savedTheme && !appearanceLoading" class="updated-note">Тема сохранена</span>
        </div>
        <p v-if="appearanceError" class="settings-inline-error" role="alert">{{ appearanceError }}</p>
      </form>

      <form class="settings-card" @submit.prevent="saveTimezone">
        <h2>Часовой пояс</h2>
        <p>Применяется к отметкам времени, графикам, журналам и границам календарных периодов. В базе время остаётся в UTC.</p>
        <div class="form-field">
          <label for="display-timezone">Часовой пояс отображения</label>
          <select id="display-timezone" v-model="timezone" class="form-control" :disabled="timezoneLoading || timezoneSaving">
            <option value="system">Автоматически — как на этом устройстве ({{ systemTimezone }})</option>
            <option v-for="zone in timeZones" :key="zone" :value="zone">{{ zone }}</option>
          </select>
        </div>
        <div class="settings-actions">
          <button class="button button-primary" type="submit" :disabled="timezoneLoading || timezoneSaving || timezone === savedTimezone">
            <Save :size="15" />{{ timezoneSaving ? 'Сохраняю…' : 'Сохранить часовой пояс' }}
          </button>
          <span v-if="timezone === savedTimezone && !timezoneLoading" class="updated-note">Часовой пояс сохранён</span>
        </div>
        <p v-if="timezoneError" class="settings-inline-error" role="alert">{{ timezoneError }}</p>
      </form>

      <aside class="settings-aside">
        <strong><Gauge :size="16" /> О настройках</strong>
        Интервал обновления хранится на сервере и на этом устройстве. Тема и часовой пояс сохраняются отдельно для вашей учётной записи. Ручное обновление доступно на каждой странице мониторинга.
      </aside>
    </div>
  </section>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { CircleCheck, Gauge, Save, TriangleAlert } from 'lucide-vue-next';
import api from '@/api/api';
import { applyThemePreference, themePreferenceEvent, type ThemePreference } from '@/utils/appearance.mjs';
import { applyTimezonePreference } from '@/utils/timezone.mjs';
import { monitorRefreshIntervals, persistMonitorRefreshSeconds } from '@/utils/preferences';

const allowedIntervals: readonly number[] = monitorRefreshIntervals;
const refreshInterval = ref(10);
const savedInterval = ref(10);
const isAdmin = ref(false);
const collectorInterval = ref(5);
const savedCollectorInterval = ref(5);
const collectorLoading = ref(true);
const collectorSaving = ref(false);
const collectorError = ref('');
const theme = ref<ThemePreference>('system');
const savedTheme = ref<ThemePreference>('system');
const appearanceLoading = ref(true);
const appearanceSaving = ref(false);
const appearanceError = ref('');
const timezone = ref('system');
const savedTimezone = ref('system');
const timezoneLoading = ref(true);
const timezoneSaving = ref(false);
const timezoneError = ref('');
const systemTimezone = Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
const timeZones = (() => {
  const intl = Intl as typeof Intl & { supportedValuesOf?: (key: 'timeZone') => string[] };
  return ['UTC', ...(intl.supportedValuesOf?.('timeZone') ?? [
    'UTC', 'Europe/London', 'Europe/Berlin', 'Europe/Moscow', 'Asia/Dubai', 'Asia/Kolkata',
    'Asia/Shanghai', 'Asia/Tokyo', 'Australia/Sydney', 'America/New_York', 'America/Chicago',
    'America/Denver', 'America/Los_Angeles',
  ])].filter((zone, index, list) => list.indexOf(zone) === index && zone !== systemTimezone).sort((a, b) => a.localeCompare(b, 'ru'));
})();
const loading = ref(true);
const saving = ref(false);
const errorMessage = ref('');
const successMessage = ref('');
const dirty = computed(() => refreshInterval.value !== savedInterval.value);
const collectorDirty = computed(() => collectorInterval.value !== savedCollectorInterval.value);

onMounted(async () => {
  const [refreshPreference, appearance, timezoneResponse, profile] = await Promise.allSettled([api.refreshIntervalPreferences.get(), api.appearancePreferences.get(), api.timezonePreferences.get(), api.auth.me()]);
  if (refreshPreference.status === 'fulfilled') {
    const serverValue = Number(refreshPreference.value.data.data?.refresh_seconds);
    const localValue = Number(localStorage.getItem('panel_refresh_seconds'));
    const value = allowedIntervals.includes(serverValue) ? serverValue : allowedIntervals.includes(localValue) ? localValue : 10;
    refreshInterval.value = value;
    savedInterval.value = value;
  } else {
    console.error('Ошибка загрузки интервала обновления:', refreshPreference.reason);
    errorMessage.value = 'Не удалось загрузить интервал с сервера. Можно выбрать интервал и сохранить его.';
  }
  if (appearance.status === 'fulfilled') {
    theme.value = appearance.value.data.data.theme;
    savedTheme.value = theme.value;
    applyThemePreference(theme.value, document, localStorage);
  } else {
    console.error('Ошибка загрузки темы:', appearance.reason);
    appearanceError.value = 'Не удалось загрузить тему аккаунта; показана сохранённая на устройстве тема.';
  }
  appearanceLoading.value = false;
  if (timezoneResponse.status === 'fulfilled') {
    timezone.value = timezoneResponse.value.data.data.timezone;
    savedTimezone.value = timezone.value;
    applyTimezonePreference(timezone.value, localStorage, window);
  } else {
    timezoneError.value = 'Не удалось загрузить настройку часового пояса; используется часовой пояс устройства.';
  }
  timezoneLoading.value = false;
  isAdmin.value = profile.status === 'fulfilled' && profile.value.data.role === 'admin';
  if (isAdmin.value) {
    try {
      const collector = await api.adminCollectorSettings.get();
      collectorInterval.value = collector.data.data.system_gpu_interval_seconds;
      savedCollectorInterval.value = collectorInterval.value;
    } catch (error) {
      console.error('Ошибка загрузки интервала collector:', error);
      collectorError.value = 'Не удалось получить общую настройку сбора телеметрии.';
    }
  }
  collectorLoading.value = false;
  loading.value = false;
});

async function saveSettings() {
  if (!allowedIntervals.includes(refreshInterval.value)) return;
  saving.value = true;
  errorMessage.value = '';
  successMessage.value = '';
  try {
    await api.refreshIntervalPreferences.save(refreshInterval.value);
    persistMonitorRefreshSeconds(refreshInterval.value);
    savedInterval.value = refreshInterval.value;
    successMessage.value = 'Интервал обновления сохранён.';
  } catch (error) {
    console.error('Ошибка сохранения настроек:', error);
    errorMessage.value = 'Не удалось сохранить настройку. Проверьте соединение и попробуйте ещё раз.';
  } finally {
    saving.value = false;
  }
}

async function saveCollectorSettings() {
  if (!isAdmin.value || !Number.isInteger(collectorInterval.value) || collectorInterval.value < 5 || collectorInterval.value > 30) return;
  collectorSaving.value = true;
  collectorError.value = '';
  try {
    const response = await api.adminCollectorSettings.save(collectorInterval.value);
    savedCollectorInterval.value = response.data.data.system_gpu_interval_seconds;
    collectorInterval.value = savedCollectorInterval.value;
  } catch (error) {
    console.error('Ошибка сохранения интервала collector:', error);
    collectorError.value = 'Не удалось сохранить настройку. Проверьте права администратора и соединение.';
  } finally {
    collectorSaving.value = false;
  }
}

async function saveAppearance() {
  appearanceSaving.value = true;
  appearanceError.value = '';
  try {
    const response = await api.appearancePreferences.save(theme.value);
    savedTheme.value = response.data.data.theme;
    theme.value = savedTheme.value;
    applyThemePreference(savedTheme.value, document, localStorage);
    window.dispatchEvent(new CustomEvent<ThemePreference>(themePreferenceEvent, { detail: savedTheme.value }));
  } catch (error) {
    console.error('Ошибка сохранения темы:', error);
    appearanceError.value = 'Не удалось сохранить тему. Проверьте соединение и повторите попытку.';
  } finally {
    appearanceSaving.value = false;
  }
}

async function saveTimezone() {
  timezoneSaving.value = true;
  timezoneError.value = '';
  try {
    const response = await api.timezonePreferences.save(timezone.value);
    savedTimezone.value = response.data.data.timezone;
    timezone.value = savedTimezone.value;
    applyTimezonePreference(savedTimezone.value, localStorage, window);
  } catch (error) {
    console.error('Ошибка сохранения часового пояса:', error);
    timezoneError.value = 'Не удалось сохранить часовой пояс. Проверьте соединение и повторите попытку.';
  } finally {
    timezoneSaving.value = false;
  }
}
</script>
