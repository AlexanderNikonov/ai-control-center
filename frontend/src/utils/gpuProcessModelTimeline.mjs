function timestamp(value) {
  if (typeof value !== 'string' || value.length === 0) return null;
  const normalized = value.includes('T') ? value : `${value.replace(' ', 'T')}Z`;
  const parsed = Date.parse(normalized);
  return Number.isFinite(parsed) ? parsed : null;
}

/** Collapse adjacent process samples into observed model/unknown intervals without bridging gaps. */
export function buildGpuProcessModelTimeline(samples, maxGapSeconds = 20) {
  if (!Array.isArray(samples) || !Number.isFinite(maxGapSeconds) || maxGapSeconds < 1) return [];

  const ordered = samples
    .map(sample => ({ sample, at: timestamp(sample?.sampled_at) }))
    .filter(item => item.at !== null)
    .sort((a, b) => a.at - b.at);
  const groups = [];

  for (const { sample, at } of ordered) {
    const rawModelId = typeof sample.model_id === 'string' ? sample.model_id.trim() : '';
    const modelId = rawModelId.length > 0 ? rawModelId : null;
    const current = groups.at(-1);
    const gapSeconds = current ? (at - current.lastEpoch) / 1000 : Infinity;

    if (current && current.model_id === modelId && gapSeconds <= maxGapSeconds) {
      current.last_at = sample.sampled_at;
      current.lastEpoch = at;
      current.samples += 1;
      continue;
    }

    groups.push({
      model_id: modelId,
      first_at: sample.sampled_at,
      last_at: sample.sampled_at,
      lastEpoch: at,
      samples: 1,
    });
  }

  return groups.map(({ lastEpoch, ...group }) => group);
}
