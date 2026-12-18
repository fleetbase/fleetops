import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import DashboardCardComponent from '../../utils/dashboard-card';
import { trendPeriod } from '../../utils/widget-period';

const PERIODS = ['7d', '14d', '30d'];

/**
 * <Widget::OrdersByStatus @metricPeriod="7d" />
 *
 * "Order volume": the orders created each day, stacked by status, from
 * `fleet-ops/analytics/orders-by-status`. Follows the dashboard's period (the last 7 days
 * on Today); without one it has a switch of its own.
 */
export default class WidgetOrdersByStatusComponent extends DashboardCardComponent {
    static widgetId = 'fleet-ops-orders-by-status-widget';

    @tracked ownPeriod;

    periods = PERIODS;

    get endpoint() {
        return 'orders-by-status';
    }

    get period() {
        return trendPeriod(this.args.metricPeriod, this.ownPeriod ?? '14d');
    }

    get params() {
        return { period: this.period };
    }

    get days() {
        return parseInt(this.period, 10);
    }

    /** The statuses that had any orders, so the legend lists nothing that is not drawn. */
    get datasets() {
        return (this.data?.datasets ?? [])
            .filter((dataset) => dataset.data.some((count) => count > 0))
            .map((dataset) => ({ ...dataset, maxBarThickness: 26, borderRadius: 3 }));
    }

    get total() {
        return this.datasets.reduce((sum, dataset) => dataset.data.reduce((subtotal, count) => subtotal + count, sum), 0);
    }

    get chartOptions() {
        return {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { position: 'bottom', labels: { boxWidth: 8, boxHeight: 8, usePointStyle: true, padding: 14, font: { size: 11 } } },
                tooltip: { mode: 'index', intersect: false },
            },
            scales: {
                x: { stacked: true, grid: { display: false }, ticks: { maxRotation: 0, autoSkipPadding: 12, font: { size: 11 } } },
                y: {
                    stacked: true,
                    beginAtZero: true,
                    border: { display: false },
                    grid: { color: 'rgba(148, 163, 184, 0.18)' },
                    ticks: { precision: 0, maxTicksLimit: 5, font: { size: 11 } },
                },
            },
        };
    }

    @action setPeriod(period) {
        this.ownPeriod = period;
        this.reload();
    }
}
