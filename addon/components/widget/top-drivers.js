import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import DashboardCardComponent from '../../utils/dashboard-card';

const SORTS = ['orders_completed', 'on_time', 'distance'];

/**
 * <Widget::TopDrivers @metricPeriod="7d" />
 *
 * The drivers who completed the most orders, were the most punctual or drove the furthest,
 * from `fleet-ops/analytics/top-drivers`. Follows the dashboard's period; without one it
 * reports on the last 30 days.
 */
export default class WidgetTopDriversComponent extends DashboardCardComponent {
    static widgetId = 'fleet-ops-top-drivers-widget';

    @tracked selectedSort;

    sorts = SORTS;

    get endpoint() {
        return 'top-drivers';
    }

    get sortBy() {
        return this.selectedSort ?? 'orders_completed';
    }

    get params() {
        return { period: this.args.metricPeriod ?? '30d', limit: 10, sort_by: this.sortBy };
    }

    get rows() {
        return (this.data?.rows ?? []).map((row, index) => ({
            ...row,
            rank: index + 1,
            // 0% is a figure; null means no order had a time to be late for.
            onTime: typeof row.on_time_pct === 'number' ? { text: `${row.on_time_pct}%`, tone: onTimeTone(row.on_time_pct) } : null,
        }));
    }

    @action setSort(key) {
        this.selectedSort = key;
        this.reload();
    }
}

export function onTimeTone(percent) {
    if (percent >= 95) return 'good';
    if (percent >= 85) return 'fair';
    return 'poor';
}
