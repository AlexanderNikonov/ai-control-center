type Series = { name: string; color: string; values: Array<[string, number | null]> };
type Event = { at: string; label: string; color: string };
export function serializeTelemetryCsv(title: string, unit: string, series: Series[], events?: Event[]): string;
export function serializeTelemetryJson(title: string, unit: string, series: Series[], events?: Event[]): string;
