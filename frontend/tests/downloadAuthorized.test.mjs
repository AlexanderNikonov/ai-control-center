import test from 'node:test';
import assert from 'node:assert/strict';
import { downloadAuthorizedFile } from '../src/utils/downloadAuthorized.mjs';

function streamedResponse(chunks = [new Uint8Array([1, 2]), new Uint8Array([3])]) {
  let index = 0;
  return {
    ok: true,
    body: { getReader: () => ({
      read: async () => index < chunks.length ? { done: false, value: chunks[index++] } : { done: true },
      releaseLock() {},
    }) },
    blob: async () => 'blob',
  };
}

test('streams authenticated response chunks into a user-selected file', async () => {
  const writes = [];
  let closed = false;
  let request;
  const browserWindow = {
    showSaveFilePicker: async ({ suggestedName }) => {
      assert.equal(suggestedName, 'events.csv');
      return { createWritable: async () => ({ write: async (chunk) => writes.push([...chunk]), close: async () => { closed = true; }, abort: async () => {} }) };
    },
  };
  const mode = await downloadAuthorizedFile({
    url: 'https://panel.test/api/export', filename: 'events.csv', token: 'secret-token', browserWindow,
    documentRef: {},
    fetchImpl: async (url, options) => { request = { url, options }; return streamedResponse(); },
  });
  assert.equal(mode, 'stream');
  assert.deepEqual(writes, [[1, 2], [3]]);
  assert.equal(closed, true);
  assert.equal(request.options.headers.Authorization, 'Bearer secret-token');
  assert.equal(request.options.credentials, 'same-origin');
  assert.equal(request.url, 'https://panel.test/api/export');
});

test('uses Blob fallback when streaming-to-file API is unavailable', async () => {
  let clicked = false;
  let revoked = false;
  let timeout;
  const link = { click: () => { clicked = true; }, remove() {} };
  const browserWindow = {
    URL: { createObjectURL: (blob) => { assert.equal(blob, 'csv-blob'); return 'blob:test'; }, revokeObjectURL: (url) => { revoked = url === 'blob:test'; } },
    setTimeout: (callback) => { timeout = callback; },
  };
  const documentRef = { body: { append() {} }, createElement: () => link };
  const mode = await downloadAuthorizedFile({
    url: '/api/export', filename: 'events.csv', token: 'token', browserWindow, documentRef,
    fetchImpl: async () => ({ ok: true, body: null, blob: async () => 'csv-blob' }),
  });
  assert.equal(mode, 'blob');
  assert.equal(link.download, 'events.csv');
  assert.equal(clicked, true);
  timeout();
  assert.equal(revoked, true);
});

test('aborts a selected file and rejects failed or unauthenticated exports', async () => {
  let aborted = false;
  const browserWindow = { showSaveFilePicker: async () => ({ createWritable: async () => ({ write: async () => {}, close: async () => {}, abort: async () => { aborted = true; } }) }) };
  await assert.rejects(() => downloadAuthorizedFile({
    url: '/api/export', filename: 'events.csv', token: 'token', browserWindow, documentRef: {},
    fetchImpl: async () => ({ ok: false, status: 401 }),
  }), /Сеанс авторизации завершён/);
  assert.equal(aborted, true);
  await assert.rejects(() => downloadAuthorizedFile({ url: '/api/export', filename: 'x.csv', token: null }), /Сеанс авторизации/);
});
