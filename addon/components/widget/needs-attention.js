import DashboardCardComponent from '../../utils/dashboard-card';

/** How each kind of item looks: its badge and its tone. */
const KINDS = {
    stale_gps: { badge: '▲', tone: 'warn' },
    unassigned: { badge: '!', tone: 'info' },
    unscheduled: { badge: '◷', tone: 'plan' },
};

/**
 * <Widget::NeedsAttention />
 *
 * "Needs attention" (S2, C2_Dashboard): drivers whose GPS has gone quiet (Call),
 * orders with no driver (Assign) and orders without a slot (Schedule), from
 * `fleet-ops/analytics/dashboard-attention`.
 */
export default class WidgetNeedsAttentionComponent extends DashboardCardComponent {
    get endpoint() {
        return 'dashboard-attention';
    }

    get count() {
        return this.data?.count ?? 0;
    }

    get rows() {
        return (this.data?.items ?? []).filter((item) => KINDS[item.type]).map((item) => ({ ...item, ...KINDS[item.type], ...this.target(item) }));
    }

    /** Where the row's button goes: a phone call, or a page. */
    target(item) {
        if (item.type === 'stale_gps') {
            return { href: item.phone ? `tel:${item.phone}` : null };
        }
        if (item.type === 'unassigned') {
            return { route: this.engineRoute('operations.orders.index') };
        }
        return { route: this.engineRoute('operations.scheduler.index') };
    }
}
