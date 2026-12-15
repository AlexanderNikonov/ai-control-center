import type { LlmRequestTokenUsageBucket } from '@/api/api';

export function normalizeModelRequestTokenBuckets(buckets: unknown): {
  buckets: LlmRequestTokenUsageBucket[];
  invalidCount: number;
};
