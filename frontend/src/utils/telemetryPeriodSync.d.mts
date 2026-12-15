export interface SharedTelemetryPeriod {
  period: string;
  from: string;
  to: string;
  source?: string;
}
export interface TelemetryPeriodRange {
  period: string;
  from: Date;
  to: Date;
}
export const sharedTelemetryPeriodEvent: string;
export function publishTelemetryPeriod(
  range: TelemetryPeriodRange,
  storage: Pick<Storage, 'setItem'>,
  eventTarget: Pick<Window, 'dispatchEvent'>,
  source?: string,
): SharedTelemetryPeriod;
