import test from 'node:test';
import assert from 'node:assert/strict';
import { selectModelLifecycleChartEvents } from '../src/utils/modelLifecycleChartEvents.mjs';

const from = new Date('2026-12-13T10:00:00Z');
const to = new Date('2026-12-13T11:00:00Z');

test('creates UTC markers for known transitions within the selected period', () => {
  assert.deepEqual(selectModelLifecycleChartEvents([
      { observed_at: '2026-12-13 09:59:59', to_status: 'loaded' },
      { observed_at: '2026-12-13 10:15:00', to_status: 'loading' },
      { observed_at: '2026-12-13 10:45:00', to_status: 'load_error' },
      { observed_at: '2026-12-13T10:50:00+00:00', to_status: 'unloading' },
      { observed_at: '2026-12-13 11:00:01', to_status: 'unloaded' },
      { observed_at: '2026-12-13 10:30:00', to_status: 'unknown' },
    ], from, to), [
      { at: '2026-12-13T10:15:00.000Z', label: 'Начало загрузки', color: '#5974d9' },
      { at: '2026-12-13T10:45:00.000Z', label: 'Ошибка загрузки', color: '#b42335' },
      { at: '2026-12-13T10:50:00.000Z', label: 'Начало выгрузки', color: '#dc9a36' },
    ]);
});

test('keeps only the latest bounded markers and orders them chronologically', () => {
    const events = Array.from({ length: 10 }, (_, index) => ({
      observed_at: `2026-12-13 10:${String(index).padStart(2, '0')}:00`, to_status: 'loaded',
    })).reverse();
    const markers = selectModelLifecycleChartEvents(events, from, to, 3);
    assert.deepEqual(markers.map(marker => marker.at), [
      '2026-12-13T10:07:00.000Z', '2026-12-13T10:08:00.000Z', '2026-12-13T10:09:00.000Z',
    ]);
});

test('rejects invalid ranges and caps marker count', () => {
    const events = Array.from({ length: 30 }, (_, index) => ({
      observed_at: `2026-12-13 10:${String(index).padStart(2, '0')}:00`, to_status: 'loaded',
    }));
    assert.deepEqual(selectModelLifecycleChartEvents(events, to, from), []);
    assert.equal(selectModelLifecycleChartEvents(events, from, to, 100).length, 20);
});

test('skips malformed lifecycle timestamps without throwing', () => {
    assert.deepEqual(selectModelLifecycleChartEvents([
      { observed_at: 'not-a-date', to_status: 'loaded' },
      { observed_at: '', to_status: 'loading' },
      { observed_at: null, to_status: 'loaded' },
      { observed_at: '2026-02-31 10:30:00', to_status: 'loaded' },
      { observed_at: '999999-01-01T00:00:00Z', to_status: 'loaded' },
      { observed_at: {}, to_status: 'loaded' },
      { observed_at: '2026-12-13 10:30:00', to_status: 'loaded' },
    ], from, to), [
      { at: '2026-12-13T10:30:00.000Z', label: 'Модель готова', color: '#168253' },
    ]);
});
