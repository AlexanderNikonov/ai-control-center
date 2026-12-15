export function loadChartSeriesPreferences(identity: string | null, fetchAll: () => Promise<Record<string, string[]>>): Promise<Record<string, string[]>>;
export function saveChartSeriesPreference(identity: string | null, key: string, hidden: string[], save: (key: string, hidden: string[]) => Promise<unknown>, delay?: number): void;
export function cachedChartSeriesPreference(identity: string | null, key: string): string[] | null;
export function clearChartSeriesPreferences(): void;
