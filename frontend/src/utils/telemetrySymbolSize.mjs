/**
 * Keep measured samples visible when gap markers split a series into short
 * runs. Interior points are rendered as a connected line to avoid thousands
 * of overlapping symbols; endpoints remain inspectable in the tooltip.
 *
 * @param {Array<[string, number | null]>} values
 * @param {number} index
 * @returns {number}
 */
export function telemetrySymbolSize(values, index) {
  if (!Array.isArray(values) || !Number.isInteger(index) || index < 0 || index >= values.length) return 0;
  const point = values[index];
  if (!Array.isArray(point) || point[1] === null || !Number.isFinite(point[1])) return 0;
  const previous = values[index - 1];
  const next = values[index + 1];
  return previous?.[1] == null || next?.[1] == null ? 5 : 0;
}
