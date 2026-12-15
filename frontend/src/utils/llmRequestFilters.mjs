const allowedStatuses = new Set(['in_progress', 'completed', 'error', 'cancelled']);
const allowedEndpoints = new Set(['chat_completions', 'responses', 'completions', 'embeddings']);
const allowedSources = new Set(['opencode', 'codex', 'open_webui', 'unknown']);

function safeIdentifier(value, maxLength) {
  return typeof value === 'string' && value.length <= maxLength && /^[A-Za-z0-9._:_-]*$/.test(value) ? value : '';
}

export function normalizeLlmRequestFilters(value) {
  const filters = value && typeof value === 'object' && !Array.isArray(value) ? value : {};
  return {
    model_id: safeIdentifier(filters.model_id, 191),
    status: allowedStatuses.has(filters.status) ? filters.status : '',
    endpoint: allowedEndpoints.has(filters.endpoint) ? filters.endpoint : '',
    client_source: allowedSources.has(filters.client_source) ? filters.client_source : '',
    request_id: safeIdentifier(filters.request_id, 64),
  };
}
