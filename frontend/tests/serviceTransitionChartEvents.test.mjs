import test from 'node:test';
import assert from 'node:assert/strict';
import { selectServiceTransitionChartEvents } from '../src/utils/serviceTransitionChartEvents.mjs';

const from = new Date('2026-12-13T10:00:00Z');
const to = new Date('2026-12-13T11:00:00Z');

test('maps observed service transitions to safe, explicitly sampled markers', () => {
  assert.deepEqual(selectServiceTransitionChartEvents([
    { observed_at: '2026-12-13 09:59:59', kind: 'state_change', unit: 'service-a.service' },
    { observed_at: '2026-12-13T10:30:00+00:00', kind: 'restart_count_increase', unit: 'service-b.service' },
    { observed_at: '2026-12-13 10:15:00', kind: 'state_change', unit: 'service-a.service' },
    { observed_at: '2026-12-13 10:45:00', kind: 'unknown', unit: 'service-c.service' },
    { observed_at: 'not-a-time', kind: 'state_change', unit: 'service-d.service' },
    { observed_at: '2026-12-13 10:20:00', kind: 'state_change', unit: 'x'.repeat(121) },
  ], from, to), [
    { at: '2026-12-13T10:15:00.000Z', label: 'Обнаружено изменение состояния сервиса', color: '#64748b' },
    { at: '2026-12-13T10:30:00.000Z', label: 'Обнаружен рестарт сервиса', color: '#c58a16' },
  ]);
});

test('bounds and chronologically orders the latest event markers', () => {
  const events = Array.from({ length: 10 }, (_, index) => ({
    observed_at: `2026-12-13 10:${String(index).padStart(2, '0')}:00`,
    kind: 'state_change', unit: 'service-a.service',
  })).reverse();
  assert.deepEqual(selectServiceTransitionChartEvents(events, from, to, 2).map(event => event.at), [
    '2026-12-13T10:08:00.000Z', '2026-12-13T10:09:00.000Z',
  ]);
  assert.deepEqual(selectServiceTransitionChartEvents(events, to, from), []);
});
