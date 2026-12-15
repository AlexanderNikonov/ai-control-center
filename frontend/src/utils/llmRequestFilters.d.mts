export interface LlmRequestFilters {
  model_id: string;
  status: string;
  endpoint: string;
  client_source: string;
  request_id: string;
}
export function normalizeLlmRequestFilters(value: unknown): LlmRequestFilters;
