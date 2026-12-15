<template>
  <div class="period-controls surface">
    <label class="period-label" for="telemetry-period">Период истории</label>
    <select id="telemetry-period" v-model="period" @change="onPeriodChange">
      <option v-for="option in telemetryPeriodOptions" :key="option[0]" :value="option[0]">{{ option[1] }}</option>
    </select>
    <span class="period-hint">{{ period === 'live' ? 'Период обновляется вместе с текущими данными.' : 'Исторический диапазон фиксирован до выбора периода или ручного обновления.' }}</span>
    <template v-if="period === 'custom'">
      <label class="period-date"><span>Начало</span><input v-model="customFrom" type="datetime-local" /></label>
      <label class="period-date"><span>Окончание</span><input v-model="customTo" type="datetime-local" /></label>
      <button class="button button-primary" :disabled="!validCustom || busy" @click="applyCustom">Показать</button>
      <span v-if="customFrom && customTo && !validCustom" class="period-error" role="alert">Начало должно быть раньше окончания.</span>
    </template>
  </div>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { publishSharedTelemetryPeriod, resolveTelemetryPeriod, sharedTelemetryPeriodEvent, telemetryPeriodOptions, toLocalDateTimeValue, type SharedTelemetryPeriod } from '@/utils/telemetryPeriod';
import { fromTimezoneDateTimeInput, timezonePreferenceEvent } from '@/utils/timezone.mjs';

const props = withDefaults(defineProps<{ modelValue: string; storageKey?: string; busy?: boolean }>(), { storageKey: 'telemetry_history_period', busy: false });
const emit = defineEmits<{ 'update:modelValue': [value: string]; apply: [range: { from: Date; to: Date; period: string }] }>();
const period = ref(props.modelValue);
const now = new Date();
const customTo = ref(toLocalDateTimeValue(now));
const customFrom = ref(toLocalDateTimeValue(new Date(now.getTime() - 60 * 60_000)));
const validCustom = computed(() => {
  const from = fromTimezoneDateTimeInput(customFrom.value);
  const to = fromTimezoneDateTimeInput(customTo.value);
  return Boolean(from && to && from.getTime() < to.getTime());
});

function onPeriodChange(): void {
  emit('update:modelValue', period.value);
  localStorage.setItem(props.storageKey, period.value);
  if (period.value !== 'custom') {
    const range = resolveTelemetryPeriod(period.value);
    emit('apply', range);
    publishSharedTelemetryPeriod(range, props.storageKey);
  }
}
function applyCustom(): void {
  if (validCustom.value) {
    const range = resolveTelemetryPeriod('custom', customFrom.value, customTo.value);
    emit('apply', range);
    publishSharedTelemetryPeriod(range, props.storageKey);
  }
}

function onSharedPeriod(event: Event): void {
  const detail = (event as CustomEvent<SharedTelemetryPeriod>).detail;
  if (detail?.source === props.storageKey) return;
  if (!detail || !telemetryPeriodOptions.some(([key]) => key === detail.period)) return;
  period.value = detail.period;
  emit('update:modelValue', detail.period);
  localStorage.setItem(props.storageKey, detail.period);
  if (detail.period === 'custom') {
    customFrom.value = toLocalDateTimeValue(new Date(detail.from));
    customTo.value = toLocalDateTimeValue(new Date(detail.to));
  }
  emit('apply', { from: new Date(detail.from), to: new Date(detail.to), period: detail.period });
}

function onTimezoneChange(): void {
  const from = localStorage.getItem('telemetry_global_from');
  const to = localStorage.getItem('telemetry_global_to');
  if (from && to && period.value === 'custom') {
    customFrom.value = toLocalDateTimeValue(new Date(from));
    customTo.value = toLocalDateTimeValue(new Date(to));
  }
}

watch(() => props.modelValue, (value) => { if (period.value !== value) period.value = value; });
onMounted(() => {
  window.addEventListener(sharedTelemetryPeriodEvent, onSharedPeriod);
  window.addEventListener(timezonePreferenceEvent, onTimezoneChange);
  const globalSaved = localStorage.getItem('telemetry_global_period');
  const saved = globalSaved || localStorage.getItem(props.storageKey);
  if (saved && telemetryPeriodOptions.some(([key]) => key === saved) && period.value !== saved) {
    period.value = saved;
    emit('update:modelValue', saved);
  }
  if (saved && globalSaved) {
    const storedFrom = localStorage.getItem('telemetry_global_from');
    const storedTo = localStorage.getItem('telemetry_global_to');
    const range = saved === 'custom' && storedFrom && storedTo
      ? { from: new Date(storedFrom), to: new Date(storedTo), period: saved }
      : resolveTelemetryPeriod(saved, customFrom.value, customTo.value);
    if (saved === 'custom' && storedFrom && storedTo) {
      customFrom.value = toLocalDateTimeValue(range.from);
      customTo.value = toLocalDateTimeValue(range.to);
    }
    emit('apply', range);
  } else if (saved && telemetryPeriodOptions.some(([key]) => key === saved)) {
    publishSharedTelemetryPeriod(resolveTelemetryPeriod(saved, customFrom.value, customTo.value), props.storageKey);
  }
});
onBeforeUnmount(() => {
  window.removeEventListener(sharedTelemetryPeriodEvent, onSharedPeriod);
  window.removeEventListener(timezonePreferenceEvent, onTimezoneChange);
});
</script>

<style scoped>
.period-controls { display: flex; flex-wrap: wrap; align-items: end; gap: 10px; margin: 0 0 14px; padding: 12px; }
.period-label { align-self: center; color: var(--muted); font-size: 11px; font-weight: 650; }
.period-hint { align-self: center; color: var(--muted); font-size: 10px; }
.period-controls select, .period-date input { min-height: 36px; max-width: 100%; padding: 0 10px; color: var(--ink); background: var(--surface); border: 1px solid var(--line); border-radius: 9px; font-size: 11px; }
.period-controls select { min-width: min(230px, 100%); }
.period-date { display: grid; gap: 4px; color: var(--muted); font-size: 10px; }
.period-error { color: var(--danger); font-size: 11px; }
@media (max-width: 600px) { .period-controls { align-items: stretch; } .period-controls > * { min-width: 100%; } .period-label { align-self: auto; } }
</style>
