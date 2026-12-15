export function shouldPollLiveTelemetry(period, visible = true) {
  return period === 'live' && visible;
}
