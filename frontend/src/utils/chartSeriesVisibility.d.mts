export function chartSeriesStorageKey(key: string): string;
export function readHiddenChartSeries(storage: Pick<Storage, 'getItem'>, key: string, availableNames: string[]): string[];
export function writeHiddenChartSeries(storage: Pick<Storage, 'setItem'>, key: string, hiddenNames: string[], availableNames: string[]): string[];
export function selectedChartSeries(hiddenNames: string[], availableNames: string[]): Record<string, boolean>;
export function visibleChartSeries<T extends { name: string }>(series: T[], hiddenNames: string[]): T[];
export function chartExportSeries<T extends { name: string }>(series: T[], hiddenNames: string[], scope?: 'visible' | 'all'): T[];
