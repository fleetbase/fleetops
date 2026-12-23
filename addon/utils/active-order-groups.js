/**
 * The canvas active orders panel's groups (Q2): every order, the late ones, those waiting
 * for a driver and those on their way.
 */

/** Statuses an order has before it is on its way. */
export const NOT_STARTED = ['created', 'pending', 'dispatched', 'assigned'];

/** Statuses an order is done with; it is not active, whatever list it came from. */
export const FINISHED = ['completed', 'canceled', 'cancelled', 'order_canceled', 'expired', 'returned'];

export const ORDER_GROUPS = ['all', 'late', 'unassigned', 'en_route'];

/** Whether an order is still open, whatever its order type calls the step it is at. */
export function isOpen(order) {
    return Boolean(order?.status) && !FINISHED.includes(order.status);
}

/** Late: its scheduled time has passed and it has not started. */
export function isLate(order, now = new Date()) {
    const scheduled = order?.scheduled_at ? new Date(order.scheduled_at) : null;
    if (!scheduled || Number.isNaN(scheduled.getTime())) {
        return false;
    }
    return scheduled.getTime() < now.getTime() && (!order.status || NOT_STARTED.includes(order.status));
}

/**
 * Whether an order has a driver, by any field that says so: a record loaded from a table
 * may have its driver's name or the flag without the relationship (or its uuid).
 */
export function hasDriver(order) {
    return Boolean(order?.driver_assigned?.id || order?.driver_assigned_uuid || order?.has_driver_assigned || order?.driver_name);
}

/** The name of the order's driver, or null. */
export function driverNameOf(order) {
    return order?.driver_assigned?.name || order?.driver_name || null;
}

function idOf(order) {
    return order?.public_id ?? order?.id;
}

/**
 * The orders in each group, each order once, finished ones left out. Unassigned and en
 * route go by whether the order has a driver, not by the list it came from.
 *
 * @param {Array} unassigned Orders without a driver
 * @param {Array} active Orders with a driver, not finished
 * @returns {{all: Array, late: Array, unassigned: Array, en_route: Array}}
 */
export function groupOrders(unassigned = [], active = [], now = new Date()) {
    const seen = new Set();
    const all = [];
    for (const order of [...unassigned, ...active]) {
        const id = idOf(order);
        if (!seen.has(id) && !FINISHED.includes(order?.status)) {
            seen.add(id);
            all.push(order);
        }
    }

    return {
        all,
        late: all.filter((order) => isLate(order, now)),
        unassigned: all.filter((order) => !hasDriver(order)),
        en_route: all.filter((order) => hasDriver(order)),
    };
}

/** What a row's left bar and status show: late first, then whether it has a driver. */
export function toneOf(order, now = new Date()) {
    if (isLate(order, now)) {
        return 'late';
    }
    return hasDriver(order) ? 'en_route' : 'unassigned';
}
