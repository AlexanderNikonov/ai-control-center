type Series = { values: Array<[string, number | null]> };

export function telemetryYAxisBounds(
  series: Series[],
  min: number | undefined,
  max: number | undefined,
): { min: number | undefined; max: number | undefined; zeroHeadroom: boolean };
