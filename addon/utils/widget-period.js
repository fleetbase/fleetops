/** The dashboard's metrics-API windows and the name each goes by in translations. */
const PERIOD_KEYS = { today: 'today', '7d': 'week', '30d': 'month' };

/** `today`, `week` or `month` for a metrics-API window; `today` for any other. */
export function periodKey(metricPeriod) {
    return PERIOD_KEYS[metricPeriod] ?? 'today';
}

/**
 * The window a chart over days reports on: the dashboard's, or `fallback` where the
 * dashboard has no period (the classic layout). One day is a single point, so on
 * Today a trend shows the last 7 days instead, and says so.
 */
export function trendPeriod(metricPeriod, fallback) {
    if (!metricPeriod) {
        return fallback;
    }
    return metricPeriod === 'today' ? '7d' : metricPeriod;
}
