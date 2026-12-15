import { normalizeModelTelemetryTimestamp } from './modelTelemetryTimestamp.mjs';

/** Keep token usage history safe for time-series charts. */
export function normalizeModelRequestTokenBuckets(buckets) {
  if (!Array.isArray(buckets)) return { buckets: [], invalidCount: 0 };

  let invalidCount = 0;
  const normalized = buckets.flatMap(bucket => {
    const bucketAt = normalizeModelTelemetryTimestamp(bucket?.bucket_at);
    if (bucketAt === null) {
      invalidCount += 1;
      return [];
    }
    return [{ ...bucket, bucket_at: bucketAt }];
  });

  return { buckets: normalized, invalidCount };
}
