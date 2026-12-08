import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { ORDER_GROUPS, groupOrders, toneOf } from '../../utils/active-order-groups';

function humanize(status) {
    const text = String(status ?? '')
        .replace(/[_-]+/g, ' ')
        .trim();
    return text ? text.charAt(0).toUpperCase() + text.slice(1) : '';
}

/**
 * `Map::ActiveOrdersPanel` — the canvas list of active orders (Q2), opened by the
 * control column's Active orders button and placed beside it.
 *
 * Grouped All / Late / Unassigned / En route, one compact row per order: its tracking
 * number and status, the driver and the route, and when it is due. Choosing a row
 * opens the order. It loads only the orders (`orderListOverlay.loadOrders`), not the
 * fleets the classic overlay lists. The classic layout keeps `Map::OrderListOverlay`.
 */
export default class MapActiveOrdersPanelComponent extends Component {
    @service orderListOverlay;
    @service hostRouter;
    @service intl;

    @tracked group = 'all';
    @tracked query = '';

    constructor() {
        super(...arguments);
        if (!this.orderListOverlay.loaded) {
            this.orderListOverlay.loadOrders.perform();
        }
    }

    get isLoading() {
        return this.orderListOverlay.loadOrders.isRunning && !this.orderListOverlay.loaded;
    }

    get grouped() {
        return groupOrders(this.orderListOverlay.unassignedOrders ?? [], this.orderListOverlay.activeOrders ?? []);
    }

    get groups() {
        const grouped = this.grouped;
        return ORDER_GROUPS.map((group) => ({
            group,
            label: this.intl.t(`map.active-orders-panel.group.${group}`),
            count: grouped[group].length,
            selected: this.group === group,
        }));
    }

    get total() {
        return this.grouped.all.length;
    }

    get rows() {
        const unassignedIds = new Set((this.orderListOverlay.unassignedOrders ?? []).map((order) => order.public_id ?? order.id));
        const needle = this.query.trim().toLowerCase();
        return this.grouped[this.group]
            .filter(
                (order) =>
                    !needle ||
                    [order.tracking, order.public_id, order.driver_assigned?.name, order.pickupName, order.dropoffName].some((v) =>
                        String(v ?? '')
                            .toLowerCase()
                            .includes(needle)
                    )
            )
            .map((order) => {
                const tone = toneOf(order, unassignedIds);
                const driver = order.driver_assigned?.name;
                const route = [order.pickupName, order.dropoffName].filter(Boolean).join(' → ');
                return {
                    order,
                    tone,
                    id: order.tracking ?? order.public_id,
                    status: tone === 'late' ? this.intl.t('map.active-orders-panel.group.late') : humanize(order.status),
                    line: [driver, route].filter(Boolean).join(' · '),
                    due: order.scheduledAtTime,
                };
            });
    }

    @action setGroup(group) {
        this.group = group;
    }

    @action setQuery(event) {
        this.query = event.target.value;
    }

    @action open(row) {
        return this.hostRouter.transitionTo('console.fleet-ops.operations.orders.index.details', row.order.public_id);
    }
}
