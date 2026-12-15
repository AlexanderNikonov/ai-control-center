function finite(value) {
  if (value === null || value === undefined || value === '') return null;
  const parsed = Number(value);
  return Number.isFinite(parsed) ? parsed : null;
}

export function activeSlotContextPercent(activeSlots, contextPerSlot, promptTokens) {
  const slots = finite(activeSlots);
  const context = finite(contextPerSlot);
  const prompt = finite(promptTokens);
  if (slots !== 1 || context === null || context <= 0 || prompt === null || prompt < 0) return null;
  return Math.min(100, prompt * 100 / context);
}

export function normalizeTelemetryTimestamp(value) {
  if (typeof value !== 'string' || value.length === 0) return '';
  const normalized = value.replace(' ', 'T');
  const zoned = /(?:Z|[+-]\d{2}:\d{2})$/i.test(normalized) ? normalized : `${normalized}Z`;
  const date = new Date(zoned);
  return Number.isNaN(date.getTime()) ? '' : date.toISOString();
}

export function normalizeModelSelection(stored, availableIds, fallbackIds, limit = 8) {
  const available = new Set(availableIds);
  const source = Array.isArray(stored) ? stored : fallbackIds;
  const maximum = Number.isFinite(limit) ? Math.min(8, Math.max(0, Math.trunc(limit))) : 8;
  return [...new Set(source.filter((id) => typeof id === 'string' && available.has(id)))].slice(0, maximum);
}
