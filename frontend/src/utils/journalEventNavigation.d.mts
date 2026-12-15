export interface JournalGpuIdentity {
  gpu_uuid: string;
  pci_bus_id: string;
}

export const JOURNAL_SERVICE_UNITS: readonly string[];
export function journalEventPciBdf(eventCode: unknown): string | null;
export function gpuRouteForJournalEvent(eventCode: unknown, inventory: unknown): string | null;
export function serviceRouteForJournalEvent(sourceUnit: unknown): string | null;
export function journalEventHistoryRange(occurredAt: unknown, windowMinutes?: number): { from: Date; to: Date; period: 'custom' } | null;
