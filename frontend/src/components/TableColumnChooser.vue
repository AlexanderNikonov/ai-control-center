<template>
  <details class="column-chooser">
    <summary class="button button-secondary">Колонки</summary>
    <div class="column-chooser-panel">
      <strong>Показывать в таблице</strong>
      <label v-for="column in columns" :key="column.id" class="column-choice">
        <input
          type="checkbox"
          :checked="modelValue.includes(column.id)"
          :disabled="!hydrated || (modelValue.includes(column.id) && modelValue.length === 1)"
          @change="toggle(column.id, ($event.target as HTMLInputElement).checked)"
        />
        <span>{{ column.label }}</span>
      </label>
      <p class="column-chooser-status" role="status" aria-live="polite">{{ statusText }}</p>
    </div>
  </details>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import api from '@/api/api';

export interface TableColumnOption {
  id: string;
  label: string;
}

const props = defineProps<{
  table: 'gpus' | 'requests' | 'model_compare';
  columns: TableColumnOption[];
  modelValue: string[];
}>();
const emit = defineEmits<{ 'update:modelValue': [value: string[]] }>();

const hydrated = ref(false);
const saving = ref(false);
const saveFailed = ref(false);
const loadFailed = ref(false);
let pendingValue: string[] | null = null;

const statusText = computed(() => {
  if (!hydrated.value) return 'Загружаю настройки…';
  if (saving.value) return 'Сохраняю для вашей учётной записи…';
  if (saveFailed.value) return 'Не удалось сохранить. Изменения действуют до обновления страницы.';
  if (loadFailed.value) return 'Сохранённые настройки недоступны; показаны все колонки.';
  return 'Настройки сохраняются в вашей учётной записи.';
});

onMounted(async () => {
  const allowed = new Set(props.columns.map((column) => column.id));
  try {
    const response = await api.tableColumnPreferences.get(props.table);
    const visible = response.data.data.visible.filter((id) => allowed.has(id));
    if (visible.length) emit('update:modelValue', visible);
  } catch {
    loadFailed.value = true;
  } finally {
    hydrated.value = true;
  }
});

function toggle(id: string, checked: boolean): void {
  if (!hydrated.value) return;
  const current = new Set(props.modelValue);
  if (checked) current.add(id);
  else current.delete(id);
  if (current.size === 0) return;

  const visible = props.columns.map((column) => column.id).filter((columnId) => current.has(columnId));
  emit('update:modelValue', visible);
  pendingValue = visible;
  saveFailed.value = false;
  loadFailed.value = false;
  void flushSaveQueue();
}

async function flushSaveQueue(): Promise<void> {
  if (saving.value) return;
  saving.value = true;
  try {
    while (pendingValue) {
      const visible = pendingValue;
      pendingValue = null;
      await api.tableColumnPreferences.save(props.table, visible);
    }
  } catch {
    saveFailed.value = true;
    pendingValue = null;
  } finally {
    saving.value = false;
  }
}
</script>

<style scoped>
.column-chooser { position: relative; z-index: 4; }
.column-chooser > summary { display: inline-flex; align-items: center; list-style: none; cursor: pointer; }
.column-chooser > summary::-webkit-details-marker { display: none; }
.column-chooser > summary::after { content: '⌄'; margin-left: 8px; font-size: 15px; }
.column-chooser[open] > summary::after { content: '⌃'; }
.column-chooser-panel { position: absolute; top: calc(100% + 7px); right: 0; display: grid; gap: 9px; width: min(270px, calc(100vw - 32px)); padding: 14px; border: 1px solid var(--border, #d9dee8); border-radius: 12px; background: var(--surface, #fff); box-shadow: 0 12px 34px rgb(15 23 42 / 16%); }
.column-chooser-panel > strong { font-size: 12px; }
.column-choice { display: flex; align-items: center; gap: 9px; min-height: 28px; color: var(--text, #172033); font-size: 12px; cursor: pointer; }
.column-choice input { width: 15px; height: 15px; accent-color: var(--accent, #3768d1); }
.column-chooser-status { margin: 0; color: var(--muted, #667085); font-size: 10px; line-height: 1.45; }
</style>
