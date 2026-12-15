export function observedGpuProcessDurationSeconds(process) {
  const start = Date.parse(process?.first_seen_at ?? '');
  const end = Date.parse(process?.ended_observed_at || process?.last_seen_at || '');
  if (!Number.isFinite(start) || !Number.isFinite(end) || end < start) return null;
  return Math.floor((end - start) / 1000);
}
