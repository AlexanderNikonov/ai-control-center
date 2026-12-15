import test from 'node:test';
import assert from 'node:assert/strict';
import { selectTelemetryChartEvents } from '../src/utils/telemetryChartEvents.mjs';

const from = new Date('2026-12-13T00:00:00Z');
const to = new Date('2026-12-13T02:00:00Z');

test('selects only in-range safe event codes and returns chronological severity markers', () => {
  const markers = selectTelemetryChartEvents([
    { occurred_at: '2026-12-13T02:00:01Z', event_code: 'OUTSIDE', severity: 'critical', message: 'secret' },
    { occurred_at: '2026-12-13T01:30:00Z', event_code: 'XID', severity: 'critical', message: 'raw text' },
    { occurred_at: 'invalid', event_code: 'BAD_TIME', severity: 'error' },
    { occurred_at: '2026-12-13T00:30:00Z', event_code: 'SERVICE_RESTART', severity: 'warning' },
  ], from, to, 8);

  assert.deepEqual(markers, [
    { at: '2026-12-13T00:30:00Z', label: 'SERVICE_RESTART', color: '#c58a16' },
    { at: '2026-12-13T01:30:00Z', label: 'XID', color: '#b42335' },
  ]);
});

test('bounds event labels and returns no markers for an invalid range', () => {
  const events = Array.from({ length: 30 }, (_, index) => ({
    occurred_at: new Date(from.getTime() + index * 60_000).toISOString(), event_code: `EVENT_${index}`, severity: 'error',
  }));
  assert.equal(selectTelemetryChartEvents(events, from, to, 50).length, 20);
  assert.deepEqual(selectTelemetryChartEvents(events, to, from), []);
});
