import assert from 'node:assert/strict';
import test from 'node:test';
import { normalizeLlmRequestFilters } from '../src/utils/llmRequestFilters.mjs';

test('preserves valid request history filters and fills missing values', () => {
  assert.deepEqual(normalizeLlmRequestFilters({
    model_id: 'qwen4_original-q6_k', status: 'error', endpoint: 'responses',
    client_source: 'opencode', request_id: 'req_01HABC-123', extra: 'ignored',
  }), {
    model_id: 'qwen4_original-q6_k', status: 'error', endpoint: 'responses',
    client_source: 'opencode', request_id: 'req_01HABC-123',
  });
  assert.deepEqual(normalizeLlmRequestFilters(null), {
    model_id: '', status: '', endpoint: '', client_source: '', request_id: '',
  });
});

test('drops unknown enums and unsafe or oversized identifiers', () => {
  assert.deepEqual(normalizeLlmRequestFilters({
    model_id: '../private', status: 'root', endpoint: 'admin', client_source: '203.0.113.1', request_id: 'x'.repeat(65),
  }), { model_id: '', status: '', endpoint: '', client_source: '', request_id: '' });
});
