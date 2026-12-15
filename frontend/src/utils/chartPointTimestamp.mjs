export function chartPointTimestamp(params) {
  const raw = Array.isArray(params?.value) ? params.value[0] : Array.isArray(params?.data) ? params.data[0] : null;
  if (typeof raw !== 'number' && typeof raw !== 'string') return null;
  const timestamp = new Date(raw).getTime();
  return Number.isFinite(timestamp) ? new Date(timestamp).toISOString() : null;
}
