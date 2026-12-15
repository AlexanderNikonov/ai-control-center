const asFiniteNumber = value => {
  if (typeof value !== 'number' && typeof value !== 'string') return null;
  const parsed = Number(value);
  return Number.isFinite(parsed) ? parsed : null;
};

export function makeRequestLatencySeries(buckets = []) {
  const ordered = [...buckets]
    .filter(bucket => typeof bucket.bucket_at === 'string' && Number.isFinite(Date.parse(bucket.bucket_at)))
    .sort((left, right) => Date.parse(left.bucket_at) - Date.parse(right.bucket_at));

  return [
    {
      name: 'До первого вывода (после GPU-слота)',
      color: '#58a6ff',
      values: ordered.map(bucket => [bucket.bucket_at, asFiniteNumber(bucket.first_output_avg_ms)]),
    },
    {
      name: 'Полная длительность (после GPU-слота)',
      color: '#b28be8',
      values: ordered.map(bucket => [bucket.bucket_at, asFiniteNumber(bucket.duration_avg_ms)]),
    },
  ];
}

export function makeRequestVolumeSeries(buckets = []) {
  const ordered = [...buckets]
    .filter(bucket => typeof bucket.bucket_at === 'string' && Number.isFinite(Date.parse(bucket.bucket_at)))
    .sort((left, right) => Date.parse(left.bucket_at) - Date.parse(right.bucket_at));

  return [
    {
      name: 'Запросы',
      color: '#58a6ff',
      values: ordered.map(bucket => [bucket.bucket_at, asFiniteNumber(bucket.sample_count)]),
    },
    {
      name: 'Ошибки',
      color: '#e06c75',
      values: ordered.map(bucket => [bucket.bucket_at, asFiniteNumber(bucket.error_count)]),
    },
  ];
}
