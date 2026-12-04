import Component from '@glimmer/component';

const PERIOD_KEYS = { today: 'today', '7d': 'week', '30d': 'month' };

/**
 * <Widget::KpiStrip @metricPeriod="today" />
 *
 * The Fleet-Ops dashboard's KPI row (S2, C2_Dashboard): orders in the period,
 * active orders, drivers online of all drivers, orders without a slot and
 * drivers with stale GPS. Only the orders card follows the dashboard's period;
 * the others are live counts.
 */
export default class WidgetKpiStripComponent extends Component {
    get period() {
        return this.args.metricPeriod ?? 'today';
    }

    /** today, week or month, for the orders card's label. */
    get periodKey() {
        return PERIOD_KEYS[this.period] ?? 'today';
    }
}
