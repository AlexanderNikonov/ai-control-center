export function summarizeTelemetryAvailability(
  series: Array<{ values: Array<[string, number | null]> }>,
  expectedIntervalSeconds?: number,
): { latestMeasuredAt: string | null; gapCount: number };
