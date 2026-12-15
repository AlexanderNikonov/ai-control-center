function finiteCount(value) {
  if (value === null || value === undefined || value === '') return null;
  const parsed = Number(value);
  return Number.isFinite(parsed) && parsed > 0 ? Math.floor(parsed) : null;
}

export function buildGpuPstateHistory(rows) {
  return [...rows]
    .map((row) => {
      const observed = row.pstate_observations;
      const rawStates = observed && typeof observed === 'object'
        ? Object.entries(observed)
        : typeof row.pstate === 'string' && row.pstate.trim() !== ''
          ? [[row.pstate, 1]]
          : [];
      const counts = rawStates
        .map(([name, value]) => [String(name).trim().toUpperCase(), finiteCount(value)])
        .filter(([name, count]) => /^[A-Z0-9_-]{1,8}$/.test(name) && count !== null)
        .map(([name, count]) => ({ name, count }));
      const total = finiteCount(row.pstate_observation_count) ?? counts.reduce((sum, state) => sum + state.count, 0);
      if (!row.sampled_at || total < 1 || counts.length === 0) return null;
      counts.sort((left, right) => left.name.localeCompare(right.name));
      return {
        sampledAt: row.sampled_at,
        total,
        states: counts.map((state) => ({
          ...state,
          percent: Math.round((state.count / total) * 100),
        })),
      };
    })
    .filter(Boolean)
    .sort((left, right) => Date.parse(left.sampledAt) - Date.parse(right.sampledAt));
}
