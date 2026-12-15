function finiteNumber(value) {
  if (value === null || value === undefined || value === '') return null;
  const parsed = Number(value);
  return Number.isFinite(parsed) ? parsed : null;
}

function timestampMs(value) {
  const text = String(value ?? '');
  const normalized = /(?:Z|[+-]\d{2}:?\d{2})$/i.test(text) ? text : `${text.replace(' ', 'T')}Z`;
  const parsed = Date.parse(normalized);
  return Number.isFinite(parsed) ? parsed : null;
}

export function sumModelTokenDeltas(samples, tokenKey, aggregation, fromMs, toMs, intervalSeconds = 15) {
  let tokens = 0;
  let coverageSeconds = 0;
  let intervals = 0;
  let missingIntervals = 0;

  if (aggregation === 'rollup') {
    for (const sample of samples) {
      const start = timestampMs(sample.sampled_at);
      const bucketSeconds = finiteNumber(sample.bucket_seconds) ?? intervalSeconds;
      if (start === null || bucketSeconds <= 0 || start < fromMs || start + bucketSeconds * 1000 > toMs) continue;
      const delta = finiteNumber(sample[`${tokenKey}_delta`]);
      const resets = finiteNumber(sample[`${tokenKey}_counter_resets`]);
      if (delta === null || delta < 0 || resets !== 0) {
        missingIntervals++;
        continue;
      }
      tokens += delta;
      coverageSeconds += bucketSeconds;
      intervals++;
    }
  } else {
    const ordered = [...samples].sort((a, b) => (timestampMs(a.sampled_at) ?? 0) - (timestampMs(b.sampled_at) ?? 0));
    for (let index = 1; index < ordered.length; index++) {
      const previous = ordered[index - 1];
      const current = ordered[index];
      const previousAt = timestampMs(previous.sampled_at);
      const currentAt = timestampMs(current.sampled_at);
      if (previousAt === null || currentAt === null || currentAt <= fromMs || currentAt > toMs) continue;
      const seconds = (currentAt - previousAt) / 1000;
      const before = finiteNumber(previous[tokenKey]);
      const after = finiteNumber(current[tokenKey]);
      if (previousAt < fromMs || seconds <= 0 || seconds > intervalSeconds * 2 || before === null || after === null || after < before) {
        missingIntervals++;
        continue;
      }
      tokens += after - before;
      coverageSeconds += seconds;
      intervals++;
    }
  }

  return { tokens: intervals ? tokens : null, coverage_seconds: coverageSeconds, intervals, missing_intervals: missingIntervals };
}
