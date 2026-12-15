export function nextTelemetryHistoryFrom<T extends object>(rows: T[], windowFrom: Date, overlapSeconds?: number, timestampField?: string): Date | null;
export function mergeTelemetryHistoryRows<T extends object>(existing: T[], incoming: T[], windowFrom: Date, entityKeys?: string[], maxRows?: number, timestampField?: string): T[];
