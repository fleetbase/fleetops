/**
 * Canvas shell context (crumbs, chips, backdrop request) for the orders pages.
 */

/** Owner key the orders pages request backdrop layers under. */
export const ORDERS_BACKDROP_OWNER = 'fleet-ops:orders';

/** The route the orders backdrop request belongs to (details is a child, so it keeps it). */
export const ORDERS_INDEX_ROUTE = 'console.fleet-ops.operations.orders.index';

/** Layers the orders map view shows on the live map backdrop. */
export const ORDERS_MAP_LAYERS = ['drivers', 'vehicles', 'orders'];

/** Statuses that do not count as active work. */
export const INACTIVE_ORDER_STATUSES = ['created', 'completed', 'canceled', 'cancelled', 'expired'];

const FLEET_OPS_CRUMB = { label: 'Fleet-Ops', route: 'console.fleet-ops' };

function toArray(orders) {
    if (!orders) {
        return [];
    }

    if (Array.isArray(orders)) {
        return orders;
    }

    if (typeof orders.toArray === 'function') {
        return orders.toArray();
    }

    return typeof orders[Symbol.iterator] === 'function' ? [...orders] : [];
}

/**
 * Whether an order's tracker reports its driver's location as stale.
 *
 * @param {Object} order
 * @returns {Boolean}
 */
export function isLocationStale(order) {
    return order?.tracker_data?.insights?.is_location_stale === true;
}

/**
 * Whether an order is in progress: dispatched, started, en route, and so on.
 *
 * @param {Object} order
 * @returns {Boolean}
 */
export function isActiveOrder(order) {
    const status = String(order?.status ?? '').toLowerCase();
    return status !== '' && !INACTIVE_ORDER_STATUSES.includes(status);
}

/**
 * Chips for a list of orders: how many are active, and how many have stale GPS.
 *
 * @param {Array|Object} orders An array or record array of orders
 * @returns {Array<{label: String, tone: String}>}
 */
export function ordersChips(orders) {
    const list = toArray(orders);
    const active = list.filter(isActiveOrder).length;
    const stale = list.filter(isLocationStale).length;
    const chips = [{ label: `${active} active`, tone: 'info' }];

    if (stale > 0) {
        chips.push({ label: `${stale} stale GPS`, tone: 'warn' });
    }

    return chips;
}

/**
 * Crumbs for the orders index: Fleet-Ops › Orders › <view>. The view crumb
 * titles the workspace tab "Orders · <view>".
 *
 * @param {String} ordersLabel e.g. "Orders"
 * @param {String} [viewLabel] e.g. "Map"
 * @returns {Array<Object>}
 */
export function ordersCrumbs(ordersLabel, viewLabel) {
    const crumbs = [FLEET_OPS_CRUMB, { label: ordersLabel, route: ORDERS_INDEX_ROUTE }];
    if (viewLabel) {
        crumbs.push({ label: viewLabel, tabTitle: `${ordersLabel} · ${viewLabel}` });
    }

    return crumbs;
}

/**
 * Crumbs for an order: Fleet-Ops › Orders › <tracking number>, falling back to the public id.
 *
 * @param {String} ordersLabel
 * @param {Object} order
 * @returns {Array<Object>}
 */
export function orderDetailsCrumbs(ordersLabel, order) {
    const crumbs = [FLEET_OPS_CRUMB, { label: ordersLabel, route: ORDERS_INDEX_ROUTE }];
    const label = order?.tracking || order?.public_id || order?.id;
    if (label) {
        crumbs.push({ label: String(label) });
    }

    return crumbs;
}

/**
 * A status or type code as words: `driver_enroute` → "Driver Enroute".
 *
 * @param {String} code
 * @returns {String}
 */
export function humanizeStatus(code) {
    return String(code ?? '')
        .split(/[_-]/)
        .filter(Boolean)
        .map((word) => word.charAt(0).toUpperCase() + word.slice(1))
        .join(' ');
}

/**
 * Chips for one order: its status, and stale GPS when the tracker says so.
 *
 * @param {Object} order
 * @returns {Array<{label: String, tone: String}>}
 */
export function orderDetailsChips(order) {
    const chips = [];
    const status = order?.status;
    if (status) {
        chips.push({ label: humanizeStatus(status), tone: status === 'completed' ? 'ok' : 'info' });
    }

    if (isLocationStale(order)) {
        chips.push({ label: 'Stale GPS', tone: 'warn' });
    }

    return chips;
}
