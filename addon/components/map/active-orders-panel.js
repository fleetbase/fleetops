import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { htmlSafe } from '@ember/template';
import { ORDER_GROUPS, driverNameOf, groupOrders, toneOf } from '../../utils/active-order-groups';

/** The row actions shown as buttons on a row under the pointer; the rest are in its menu. */
export const QUICK_ACTIONS = ['assign-driver', 'dispatch'];

function humanize(status) {
    const text = String(status ?? '')
        .replace(/[_-]+/g, ' ')
        .trim();
    return text ? text.charAt(0).toUpperCase() + text.slice(1) : '';
}

function idOf(order) {
    return order?.public_id ?? order?.id;
}

/**
 * `Map::ActiveOrdersPanel` — the canvas list of active orders (Q2), opened by the
 * control column's Active orders button and placed beside it.
 *
 * Grouped All / Late / Unassigned / En route, one compact row per order: its tracking
 * number and status, its driver (or Unassigned) and route, and when it is due. Choosing
 * a row opens the order. Under the pointer a row offers its quick actions (assign a
 * driver, dispatch) and a menu of all its actions; checking rows brings up the
 * selection bar with the bulk actions. Both come from the orders controller
 * (`@rowActions`, `@bulkActions`), so they match the orders table.
 *
 * It loads only the orders (`orderListOverlay.loadOrders`), not the fleets the classic
 * overlay lists. The classic layout keeps `Map::OrderListOverlay`.
 */
export default class MapActiveOrdersPanelComponent extends Component {
    @service orderListOverlay;
    @service hostRouter;
    @service intl;
    @service abilities;
    @service tableContext;

    @tracked group = 'all';
    @tracked query = '';
    @tracked selectedIds = [];
    /** The row whose action menu is open, and where the menu sits in the panel. */
    @tracked menu = null;

    #panel = null;

    constructor() {
        super(...arguments);
        if (!this.orderListOverlay.loaded) {
            this.orderListOverlay.loadOrders.perform();
        }
    }

    willDestroy() {
        super.willDestroy(...arguments);
        this.unlistenMenu();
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

    allowed(item) {
        return !item.permission || this.abilities?.can?.(item.permission) !== false;
    }

    visible(item, order) {
        return typeof item.isVisible === 'function' ? item.isVisible(order) : item.isVisible !== false;
    }

    /** The order's actions it can take now, in the controller's order. */
    actionsFor(order) {
        return (this.args.rowActions ?? []).filter((item) => item.separator || (this.allowed(item) && this.visible(item, order)));
    }

    get rows() {
        const needle = this.query.trim().toLowerCase();
        const selected = new Set(this.selectedIds);
        return this.grouped[this.group]
            .filter(
                (order) =>
                    !needle ||
                    [order.tracking, order.public_id, driverNameOf(order), order.pickupName, order.dropoffName].some((value) =>
                        String(value ?? '')
                            .toLowerCase()
                            .includes(needle)
                    )
            )
            .map((order) => {
                const tone = toneOf(order);
                const id = idOf(order);
                return {
                    order,
                    tone,
                    id: order.tracking ?? order.public_id,
                    key: id,
                    status: tone === 'late' ? this.intl.t('map.active-orders-panel.group.late') : humanize(order.status),
                    driver: driverNameOf(order),
                    route: [order.pickupName, order.dropoffName].filter(Boolean).join(' → '),
                    due: order.scheduledAtTime,
                    selected: selected.has(id),
                    quick: this.actionsFor(order)
                        .filter((item) => QUICK_ACTIONS.includes(item.id))
                        .map((item) => ({ item, id: item.id, icon: item.icon, label: item.label })),
                };
            });
    }

    get isSelecting() {
        return this.selectedIds.length > 0;
    }

    get selectedOrders() {
        const ids = new Set(this.selectedIds);
        return this.grouped.all.filter((order) => ids.has(idOf(order)));
    }

    get allSelected() {
        const rows = this.rows;
        return rows.length > 0 && rows.every((row) => row.selected);
    }

    /** What the selection bar reads: the checked orders, and how to clear them. */
    get selectionTable() {
        return { selectedRows: this.selectedOrders, untoggleSelected: this.clearSelection };
    }

    /** The bulk actions, run on the checked orders. */
    get bulkItems() {
        return (this.args.bulkActions ?? []).map((item) => (item.separator ? item : { ...item, fn: () => this.runBulk(item) }));
    }

    get menuItems() {
        if (!this.menu) {
            return [];
        }
        const items = this.actionsFor(this.menu.row.order);
        // No separator first, last or twice in a row.
        return items
            .filter((item, index) => !item.separator || (index > 0 && index < items.length - 1 && !items[index - 1].separator))
            .map((item) => (item.separator ? item : { item, id: item.id, icon: item.icon, label: item.label }));
    }

    /** The menu under its ⋯ (or above it, where it would run past the panel), its right edge at the button's. */
    get menuStyle() {
        const menu = this.menu;
        const vertical = menu?.bottom !== undefined ? `top: auto; bottom: ${menu.bottom}px` : `top: ${menu?.top ?? 0}px; bottom: auto`;
        return htmlSafe(`${vertical}; right: ${menu?.right ?? 8}px; left: auto`);
    }

    @action registerPanel(element) {
        this.#panel = element;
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

    @action toggleSelect(row) {
        this.selectedIds = row.selected ? this.selectedIds.filter((id) => id !== row.key) : [...this.selectedIds, row.key];
    }

    @action toggleAll() {
        const keys = this.rows.map((row) => row.key);
        if (this.allSelected) {
            const shown = new Set(keys);
            this.selectedIds = this.selectedIds.filter((id) => !shown.has(id));
        } else {
            this.selectedIds = [...new Set([...this.selectedIds, ...keys])];
        }
    }

    @action clearSelection() {
        this.selectedIds = [];
    }

    @action runAction(item, order) {
        this.closeMenu();
        return item.fn?.(order);
    }

    /**
     * A bulk action on the checked orders. The order actions also add the rows checked in
     * the orders table (`tableContext`); while it runs, this panel's selection stands in
     * for that table, so only these orders are sent, and a success clears the selection
     * and reloads the list.
     */
    @action runBulk(item) {
        const orders = this.selectedOrders;
        this.tableContext.table = {
            selectedRows: [],
            untoggleSelectAll: () => {
                this.clearSelection();
                this.orderListOverlay.loadOrders.perform();
            },
        };
        return item.fn?.(orders);
    }

    @action openMenu(row, event) {
        event?.stopPropagation();
        if (this.menu?.row.key === row.key) {
            return this.closeMenu();
        }
        const trigger = event?.currentTarget;
        const panel = this.#panel?.getBoundingClientRect();
        const rect = trigger?.getBoundingClientRect?.();
        const menu = {
            row,
            top: panel && rect ? Math.round(rect.bottom - panel.top + 4) : 0,
            right: panel && rect ? Math.max(8, Math.round(panel.right - rect.right)) : 8,
        };
        this.menu = menu;
        // Too long to fit under the button inside the panel: it opens above it (items 34px, separators 9px, padding 14px).
        if (panel && rect) {
            const height = this.menuItems.reduce((sum, entry) => sum + (entry.separator ? 9 : 34), 14);
            const above = Math.round(panel.bottom - rect.top + 4);
            if (menu.top + height > panel.height - 8 && panel.height - above - height >= 8) {
                this.menu = { ...menu, bottom: above };
            }
        }
        document.addEventListener('mousedown', this.onOutside, true);
        document.addEventListener('keydown', this.onMenuKeydown);
    }

    @action closeMenu() {
        this.menu = null;
        this.unlistenMenu();
    }

    @action focusMenu(element) {
        element.querySelector('[role="menuitem"]')?.focus({ preventScroll: true });
    }

    unlistenMenu() {
        document.removeEventListener('mousedown', this.onOutside, true);
        document.removeEventListener('keydown', this.onMenuKeydown);
    }

    onOutside = (event) => {
        if (!event.target?.closest?.('[data-test-active-order-actions], [data-test-active-order-menu]')) {
            this.closeMenu();
        }
    };

    onMenuKeydown = (event) => {
        if (event.key === 'Escape') {
            event.stopPropagation();
            this.closeMenu();
        }
    };
}
