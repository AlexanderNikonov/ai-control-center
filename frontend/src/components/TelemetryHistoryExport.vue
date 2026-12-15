<template>
  <section class="surface history-export" aria-labelledby="history-export-title">
    <div class="export-heading">
      <div><p class="eyebrow">Исторические данные</p><h2 id="history-export-title">Полный экспорт телеметрии</h2>
        <p>Источник, формат исходных измерений или агрегатов и период выбираются отдельно от количества точек на графике.</p></div>
      <Download :size="19" aria-hidden="true" />
    </div>
    <form class="export-controls" @submit.prevent="download('csv')">
      <label><span>Источник данных</span><select v-model="source">
        <option v-for="option in sourceOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
      </select></label>
      <label v-if="source !== 'system'"><span>{{ entityLabel }}</span><input v-model.trim="entity" maxlength="191" :placeholder="entityPlaceholder" autocomplete="off"></label>
      <label><span>Начало периода</span><input v-model="fromInput" type="datetime-local" required></label>
      <label><span>Конец периода</span><input v-model="toInput" type="datetime-local" required></label>
      <div class="export-actions">
        <button class="button button-secondary" type="submit" :disabled="busy !== '' || !rangeValid">{{ busy === 'csv' ? 'Готовлю CSV…' : 'Скачать CSV' }}</button>
        <button class="button button-secondary" type="button" :disabled="busy !== '' || !rangeValid" @click="download('json')">{{ busy === 'json' ? 'Готовлю JSON…' : 'Скачать JSON' }}</button>
      </div>
    </form>
    <p class="export-note">Выгружаются исходные измерения и доступные агрегаты с указанием уровня; переходы моделей и инциденты выгружаются как события без агрегирования. Исходные данные и агрегаты могут пересекаться — не суммируйте их вместе. Пропуски не заполняются. Safari и браузеры без потокового сохранения временно буферизуют файл в памяти.</p>
    <p v-if="errorMessage" class="export-error" role="alert">{{ errorMessage }}</p>
  </section>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Download } from 'lucide-vue-next';
import api from '@/api/api';
import { fromTimezoneDateTimeInput, timezonePreferenceEvent } from '@/utils/timezone.mjs';
import { toLocalDateTimeValue } from '@/utils/telemetryPeriod';
import { downloadAuthorizedFile } from '@/utils/downloadAuthorized.mjs';

const props = defineProps<{ range: { from: Date; to: Date } }>();
const sourceOptions = [
  { value: 'system', label: 'CPU, RAM, swap и система' }, { value: 'gpu', label: 'Видеокарты' },
  { value: 'cpu_core', label: 'Ядра CPU' }, { value: 'network', label: 'Сеть' }, { value: 'disk', label: 'Блочные устройства' },
  { value: 'filesystem', label: 'Файловые системы' }, { value: 'service', label: 'Службы' },
  { value: 'directory_size', label: 'Размеры каталогов' },
  { value: 'container', label: 'Контейнерные cgroups' }, { value: 'model', label: 'Модели' },
  { value: 'model_events', label: 'Переходы моделей' },
  { value: 'incidents', label: 'Инциденты' },
  { value: 'gpu_process', label: 'Процессы GPU' },
];
const source = ref('gpu');
const entity = ref('');
const fromInput = ref(toLocalDateTimeValue(props.range.from));
const toInput = ref(toLocalDateTimeValue(props.range.to));
const busy = ref<'' | 'csv' | 'json'>('');
const errorMessage = ref('');
const rangeValid = computed(() => {
  const from = fromTimezoneDateTimeInput(fromInput.value); const to = fromTimezoneDateTimeInput(toInput.value);
  return Boolean(from && to && from <= to);
});
const entityLabel = computed(() => ({ gpu: 'UUID видеокарты (необязательно)', gpu_process: 'UUID видеокарты (необязательно)', cpu_core: 'Индекс ядра CPU (необязательно)', network: 'Сетевой интерфейс (необязательно)', disk: 'Имя устройства (необязательно)', filesystem: 'Точка монтирования (необязательно)', directory_size: 'Разрешённый каталог (необязательно)', service: 'Systemd unit (необязательно)', container: 'Идентификатор cgroup (необязательно)', model: 'ID модели (необязательно)', model_events: 'ID модели (необязательно)', incidents: 'Ключ сущности (необязательно)' } as Record<string, string>)[source.value] ?? 'Сущность (необязательно)');
const entityPlaceholder = computed(() => ({ gpu: 'GPU-…', gpu_process: 'GPU-…', cpu_core: '0', network: 'eno1', disk: 'nvme0n1', filesystem: '/srv/ai', directory_size: 'model_store или system_journal', service: 'ai-llama-server.service', container: 'docker-…scope', model: 'qwen…', model_events: 'qwen…', incidents: 'GPU-… или server' } as Record<string, string>)[source.value] ?? '');

watch(() => [props.range.from.getTime(), props.range.to.getTime()], () => {
  fromInput.value = toLocalDateTimeValue(props.range.from);
  toInput.value = toLocalDateTimeValue(props.range.to);
});
function onTimezoneChange(): void {
  fromInput.value = toLocalDateTimeValue(props.range.from);
  toInput.value = toLocalDateTimeValue(props.range.to);
}
onMounted(() => window.addEventListener(timezonePreferenceEvent, onTimezoneChange));
onBeforeUnmount(() => window.removeEventListener(timezonePreferenceEvent, onTimezoneChange));

async function download(format: 'csv' | 'json'): Promise<void> {
  if (busy.value || !rangeValid.value) return;
  const token = localStorage.getItem('auth_token');
  if (!token) { errorMessage.value = 'Сеанс авторизации завершён. Войдите в панель и повторите выгрузку.'; return; }
  busy.value = format; errorMessage.value = '';
  const from = fromTimezoneDateTimeInput(fromInput.value); const to = fromTimezoneDateTimeInput(toInput.value);
  if (!from || !to) { errorMessage.value = 'Указанное локальное время недействительно для выбранного часового пояса.'; busy.value = ''; return; }
  const url = api.telemetry.historyExportUrl({ source: source.value, from: from.toISOString(), to: to.toISOString(), entity: entity.value || undefined, format });
  const filename = `telemetry-${source.value}-${from.toISOString().slice(0, 10)}-${to.toISOString().slice(0, 10)}.${format}`;
  try { await downloadAuthorizedFile({ url, filename, token }); }
  catch (error) { errorMessage.value = error instanceof Error ? error.message : 'Не удалось скачать телеметрию. Повторите попытку.'; }
  finally { busy.value = ''; }
}

</script>

<style scoped>
.history-export { padding: 18px; margin: 18px 0; }
.export-heading { display: flex; justify-content: space-between; gap: 16px; color: var(--text-secondary); }
.export-heading h2 { margin: 4px 0; color: var(--text-primary); font-size: 17px; }
.export-heading p:last-child, .export-note { margin: 4px 0 0; color: var(--text-secondary); font-size: 12px; line-height: 1.5; }
.export-controls { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; margin-top: 16px; }
.export-controls label { display: grid; gap: 6px; min-width: 0; }
.export-controls label span { color: var(--text-secondary); font-size: 12px; }
.export-controls input, .export-controls select { width: 100%; min-width: 0; min-height: 40px; padding: 8px 10px; border: 1px solid var(--border); border-radius: 8px; background: var(--surface-raised); color: var(--text-primary); }
.export-actions { display: flex; flex-wrap: wrap; align-items: end; gap: 8px; }
.export-note { margin-top: 12px; }
.export-error { color: var(--danger); font-size: 12px; }
@media (max-width: 700px) { .history-export { padding: 14px; } .export-controls { grid-template-columns: 1fr; } }
</style>
