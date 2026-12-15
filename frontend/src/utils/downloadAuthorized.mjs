export async function downloadAuthorizedFile({
  url,
  filename,
  token,
  fetchImpl = globalThis.fetch,
  browserWindow = globalThis.window,
  documentRef = globalThis.document,
}) {
  if (!token) throw new Error('Сеанс авторизации завершён. Войдите в панель и повторите выгрузку.');

  let writable = null;
  try {
    if (typeof browserWindow?.showSaveFilePicker === 'function') {
      const handle = await browserWindow.showSaveFilePicker({ suggestedName: filename });
      writable = await handle.createWritable();
    }

    const response = await fetchImpl(url, {
      headers: { Authorization: `Bearer ${token}`, Accept: 'application/json, text/csv' },
      credentials: 'same-origin',
    });
    if (!response.ok) {
      throw new Error(response.status === 401
        ? 'Сеанс авторизации завершён. Войдите в панель.'
        : `Сервер отклонил выгрузку (HTTP ${response.status}).`);
    }

    if (writable && response.body?.getReader) {
      const reader = response.body.getReader();
      try {
        while (true) {
          const part = await reader.read();
          if (part.done) break;
          if (part.value) await writable.write(part.value);
        }
        await writable.close();
        writable = null;
        return 'stream';
      } finally {
        reader.releaseLock();
      }
    }

    const blob = await response.blob();
    const objectUrl = browserWindow.URL.createObjectURL(blob);
    const link = documentRef.createElement('a');
    link.href = objectUrl;
    link.download = filename;
    documentRef.body.append(link);
    link.click();
    link.remove();
    browserWindow.setTimeout(() => browserWindow.URL.revokeObjectURL(objectUrl), 60_000);
    return 'blob';
  } catch (error) {
    if (writable) await writable.abort().catch(() => undefined);
    throw error;
  }
}
