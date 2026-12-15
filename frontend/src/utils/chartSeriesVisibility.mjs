const STORAGE_PREFIX = 'ai-control-center:chart-series:';

export function chartSeriesStorageKey(key) {
  return `${STORAGE_PREFIX}${String(key).trim().slice(0, 160)}`;
}

export function readHiddenChartSeries(storage, key, availableNames) {
  const allowed = new Set(availableNames);
  try {
    const parsed = JSON.parse(storage.getItem(chartSeriesStorageKey(key)) ?? '[]');
    if (!Array.isArray(parsed)) return [];
    return [...new Set(parsed.filter(name => typeof name === 'string' && allowed.has(name)))];
  } catch {
    return [];
  }
}

export function writeHiddenChartSeries(storage, key, hiddenNames, availableNames) {
  const allowed = new Set(availableNames);
  const safeNames = [...new Set(hiddenNames.filter(name => typeof name === 'string' && allowed.has(name)))];
  try {
    storage.setItem(chartSeriesStorageKey(key), JSON.stringify(safeNames));
  } catch {
    // Private browsing or a full storage quota must not break chart interaction.
  }
  return safeNames;
}

export function selectedChartSeries(hiddenNames, availableNames) {
  const hidden = new Set(hiddenNames);
  return Object.fromEntries(availableNames.map(name => [name, !hidden.has(name)]));
}

export function visibleChartSeries(series, hiddenNames) {
  const hidden = new Set(hiddenNames);
  return series.filter(line => !hidden.has(line.name));
}

export function chartExportSeries(series, hiddenNames, scope = 'visible') {
  return scope === 'all' ? series.slice() : visibleChartSeries(series, hiddenNames);
}
