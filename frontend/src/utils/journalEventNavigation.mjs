const KERNEL_EVENT_BDF = /^(?:nvidia\.xid\.\d{1,3}|pcie\.aer\.(?:corrected|uncorrected|fatal|non-fatal))@([0-9a-f]{4,8}:[0-9a-f]{2}:[0-9a-f]{2}\.[0-7])$/i;
export const JOURNAL_SERVICE_UNITS = Object.freeze([
  'ai-llama-server.service', 'ai-gpu-resource-gate.service', 'ai-gpu-health-monitor.service',
  'ai-comfyui.service', 'ai-vision-api.service', 'ai-control-center-host-agent.service',
  'docker.service', 'ai-audio-api.service', 'ai-embedding-api.service', 'ai-laravel-demo.service', 'mariadb.service',
]);
const journalServiceUnits = new Set(JOURNAL_SERVICE_UNITS);

function normalizedBdf(value) {
  if (typeof value !== 'string') return null;
  const match = value.trim().match(/^([0-9a-f]{4,8}):([0-9a-f]{2}):([0-9a-f]{2})\.([0-7])$/i);
  if (!match) return null;
  const domain = Number.parseInt(match[1], 16).toString(16).padStart(4, '0');
  return `${domain}:${match[2].toLowerCase()}:${match[3].toLowerCase()}.${match[4]}`;
}

export function journalEventPciBdf(eventCode) {
  if (typeof eventCode !== 'string') return null;
  const match = eventCode.match(KERNEL_EVENT_BDF);
  return match ? normalizedBdf(match[1]) : null;
}

export function gpuRouteForJournalEvent(eventCode, inventory) {
  const bdf = journalEventPciBdf(eventCode);
  if (!bdf || !Array.isArray(inventory)) return null;
  const matches = inventory.filter(gpu => normalizedBdf(gpu?.pci_bus_id) === bdf && typeof gpu?.gpu_uuid === 'string' && gpu.gpu_uuid.length > 0);
  return matches.length === 1 ? `/gpu/${encodeURIComponent(matches[0].gpu_uuid)}` : null;
}

export function serviceRouteForJournalEvent(sourceUnit) {
  return typeof sourceUnit === 'string' && journalServiceUnits.has(sourceUnit)
    ? `/services?unit=${encodeURIComponent(sourceUnit)}`
    : null;
}

export function journalEventHistoryRange(occurredAt, windowMinutes = 15) {
  const timestamp = typeof occurredAt === 'string' ? Date.parse(occurredAt) : Number.NaN;
  const width = Number(windowMinutes);
  if (!Number.isFinite(timestamp) || !Number.isInteger(width) || width < 1 || width > 60) return null;
  const offset = width * 60_000;
  return { from: new Date(timestamp - offset), to: new Date(timestamp + offset), period: 'custom' };
}
