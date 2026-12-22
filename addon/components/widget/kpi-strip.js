import DashboardCardComponent from '../../utils/dashboard-card';
import { periodKey } from '../../utils/widget-period';

const SLUGS = ['orders_created', 'active_live_orders', 'drivers_signed_on', 'total_drivers', 'orders_unscheduled', 'stale_gps'];

/**
 * <Widget::KpiStrip @metricPeriod="today" />
 *
 * The Fleet-Ops dashboard's KPI row (S2, C2_Dashboard): orders in the period,
 * active orders, online drivers of all drivers, orders without a slot and
 * drivers with stale GPS. Only the orders card follows the dashboard's period;
 * the others are live counts. The cards share one `fleet-ops/metrics/batch` request,
 * and each opens the page where its figure is worked on.
 */
export default class WidgetKpiStripComponent extends DashboardCardComponent {
    get url() {
        return 'fleet-ops/metrics/batch';
    }

    get params() {
        return { slugs: SLUGS.join(','), compare: 'orders_created', period: this.args.metricPeriod ?? 'today' };
    }

    /** today, week or month, for the orders card's label. */
    get periodKey() {
        return periodKey(this.args.metricPeriod);
    }

    get metrics() {
        return this.data?.metrics;
    }

    get routes() {
        return {
            orders: this.engineRoute('operations.orders.index'),
            scheduler: this.engineRoute('operations.scheduler.index'),
            drivers: this.engineRoute('management.drivers.index'),
        };
    }
}
