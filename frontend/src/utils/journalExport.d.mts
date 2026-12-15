export interface JournalExportEvent {
  occurred_at: string;
  source_unit: string;
  priority: number;
  severity: string;
  event_code: string;
  message_id: string | null;
  errno: number | null;
  message: string;
}

export function serializeJournalEventsCsv(events: JournalExportEvent[]): string;
