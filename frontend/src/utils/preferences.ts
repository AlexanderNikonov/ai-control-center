export const monitorRefreshIntervals = [5, 10, 15, 30] as const;

export function getMonitorRefreshMs(): number {
  const value = Number(localStorage.getItem('panel_refresh_seconds'));
  return monitorRefreshIntervals.includes(value as typeof monitorRefreshIntervals[number]) ? value * 1000 : 10000;
}

export function persistMonitorRefreshSeconds(value: unknown, storage: Pick<Storage, 'setItem'> = localStorage): boolean {
  if (!Number.isInteger(value) || !monitorRefreshIntervals.includes(value as typeof monitorRefreshIntervals[number])) return false;
  storage.setItem('panel_refresh_seconds', String(value));
  return true;
}
