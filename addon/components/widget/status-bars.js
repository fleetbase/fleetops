import DashboardCardComponent from '../../utils/dashboard-card';

export const BAR_COLORS = { created: '#60A5FA', dispatched: '#818CF8', en_route: '#2DD4BF', completed: '#4ADE80' };

/**
 * <Widget::StatusBars @metricPeriod="today" />
 *
 * "Orders by status" (S2, C2_Dashboard): the period's orders in four bars,
 * from `fleet-ops/analytics/dashboard-status`. Follows the dashboard's period.
 */
export default class WidgetStatusBarsComponent extends DashboardCardComponent {
    get endpoint() {
        return 'dashboard-status';
    }

    get followsPeriod() {
        return true;
    }

    get total() {
        return this.data?.total ?? 0;
    }

    get bars() {
        return (this.data?.bars ?? []).map((bar) => ({ ...bar, color: BAR_COLORS[bar.key] ?? '#94A3B8', style: `width: ${Number(bar.percent) || 0}%` }));
    }

    get periodKey() {
        return { '7d': 'week', '30d': 'month' }[this.args.metricPeriod] ?? 'today';
    }
}
