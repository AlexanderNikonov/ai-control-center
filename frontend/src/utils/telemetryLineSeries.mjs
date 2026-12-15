import { withGapMarkers } from './telemetryGaps.mjs';
import { telemetrySymbolSize } from './telemetrySymbolSize.mjs';

/**
 * Creates the shared, gap-preserving ECharts line series used by telemetry pages.
 *
 * @param {{name: string, color: string, values: Array<[string, number | null]>}} line
 * @param {number | undefined} expectedIntervalSeconds
 */
export function telemetryLineSeries(line, expectedIntervalSeconds) {
  const data = withGapMarkers(line.values, expectedIntervalSeconds);

  return {
    name: line.name,
    type: 'line',
    // Keep series on ECharts' base canvas and order them above the axes. A
    // separate zlevel canvas can composite inconsistently in embedded/browser
    // GPU paths; points remain visible while thin/flat line paths disappear.
    // This also keeps measured zeroes above the zero gridline. Explicit nulls
    // still break the path; only paint order changes.
    zlevel: 0,
    z: 100,
    color: line.color,
    data,
    showSymbol: true,
    symbolSize: (_value, params) => telemetrySymbolSize(data, params.dataIndex),
    connectNulls: false,
    smooth: false,
    lineStyle: { color: line.color, width: 3, opacity: 1, type: 'solid' },
    itemStyle: { color: line.color },
    emphasis: { focus: 'series', lineStyle: { color: line.color, width: 3.4, opacity: 1 } },
  };
}
