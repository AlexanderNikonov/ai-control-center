import test from 'node:test';
import assert from 'node:assert/strict';
import { selectContainerScopeChartEvents } from '../src/utils/containerScopeChartEvents.mjs';

const from = new Date('2026-12-13T10:00:00Z');
const to = new Date('2026-12-13T11:00:00Z');
const scope = 'a'.repeat(64);

test('maps only valid cgroup transition observations within the selected period', () => {
  assert.deepEqual(selectContainerScopeChartEvents([
    { observed_at: '2026-12-13 09:59:59', event_type: 'appeared_in_cgroup', container_id: scope },
    { observed_at: '2026-12-13 10:30:00', event_type: 'no_longer_observed', container_id: scope },
    { observed_at: '2026-12-13T10:15:00+00:00', event_type: 'scope_population_changed', container_id: scope },
    { observed_at: '2026-12-13 10:45:00', event_type: 'unknown', container_id: scope },
    { observed_at: 'not-a-time', event_type: 'appeared_in_cgroup', container_id: scope },
    { observed_at: '2026-12-13 10:20:00', event_type: 'appeared_in_cgroup', container_id: 'not-an-id' },
  ], from, to), [
    { at: '2026-12-13T10:15:00.000Z', label: 'Статус процессов изменён', color: '#64748b' },
    { at: '2026-12-13T10:30:00.000Z', label: 'Scope не наблюдается', color: '#c58a16' },
  ]);
});

test('bounds and chronologically orders the latest event markers', () => {
  const events = Array.from({ length: 10 }, (_, index) => ({
    observed_at: `2026-12-13 10:${String(index).padStart(2, '0')}:00`,
    event_type: 'appeared_in_cgroup', container_id: scope,
  })).reverse();
  assert.deepEqual(selectContainerScopeChartEvents(events, from, to, 2).map(event => event.at), [
    '2026-12-13T10:08:00.000Z', '2026-12-13T10:09:00.000Z',
  ]);
  assert.deepEqual(selectContainerScopeChartEvents(events, to, from), []);
});
