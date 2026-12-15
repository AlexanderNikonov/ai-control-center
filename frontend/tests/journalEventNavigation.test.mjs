import test from 'node:test';
import assert from 'node:assert/strict';
import { gpuRouteForJournalEvent, journalEventHistoryRange, journalEventPciBdf, serviceRouteForJournalEvent } from '../src/utils/journalEventNavigation.mjs';

test('extracts PCI BDF only from normalized Xid and AER event codes', () => {
  assert.equal(journalEventPciBdf('nvidia.xid.79@0000:07:00.0'), '0000:07:00.0');
  assert.equal(journalEventPciBdf('pcie.aer.corrected@00000000:07:00.0'), '0000:07:00.0');
  assert.equal(journalEventPciBdf('journal.priority.3'), null);
  assert.equal(journalEventPciBdf('nvidia.xid.79@../../etc/passwd'), null);
});

test('routes to a GPU only when one inventory UUID matches the exact PCI BDF', () => {
  const inventory = [
    { gpu_uuid: 'GPU-a', pci_bus_id: '00000000:07:00.0' },
    { gpu_uuid: 'GPU-b', pci_bus_id: '0000:08:00.0' },
  ];
  assert.equal(gpuRouteForJournalEvent('nvidia.xid.79@0000:07:00.0', inventory), '/gpu/GPU-a');
  assert.equal(gpuRouteForJournalEvent('nvidia.xid.79@0000:09:00.0', inventory), null);
  assert.equal(gpuRouteForJournalEvent('nvidia.xid.79@0000:07:00.0', [inventory[0], inventory[0]]), null);
});

test('routes only fixed systemd units to their service history', () => {
  assert.equal(serviceRouteForJournalEvent('mariadb.service'), '/services?unit=mariadb.service');
  assert.equal(serviceRouteForJournalEvent('ai-audio-api.service'), '/services?unit=ai-audio-api.service');
  assert.equal(serviceRouteForJournalEvent('../../etc/passwd'), null);
  assert.equal(serviceRouteForJournalEvent('unknown.service'), null);
});

test('builds a bounded symmetric event history range and rejects invalid inputs', () => {
  const range = journalEventHistoryRange('2026-12-13T19:00:00Z');
  assert.equal(range.from.toISOString(), '2026-12-13T18:45:00.000Z');
  assert.equal(range.to.toISOString(), '2026-12-13T19:15:00.000Z');
  assert.equal(journalEventHistoryRange('invalid'), null);
  assert.equal(journalEventHistoryRange('2026-12-13T19:00:00Z', 61), null);
});
