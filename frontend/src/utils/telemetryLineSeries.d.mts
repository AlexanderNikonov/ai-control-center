type TelemetryLineSource = {
  name: string;
  color: string;
  values: Array<[string, number | null]>;
};

type TelemetryLineOption = {
  name: string;
  type: 'line';
  zlevel: number;
  z: number;
  color: string;
  data: Array<[string, number | null]>;
  showSymbol: true;
  symbolSize: (_value: unknown, params: { dataIndex: number }) => number;
  connectNulls: false;
  smooth: false;
  lineStyle: { color: string; width: number; opacity: number };
  itemStyle: { color: string };
  emphasis: { focus: 'series'; lineStyle: { color: string; width: number; opacity: number } };
};

export function telemetryLineSeries(line: TelemetryLineSource, expectedIntervalSeconds?: number): TelemetryLineOption;
