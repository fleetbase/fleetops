/**
 * The canvas active orders panel's groups (Q2): every order, the late ones, those waiting
 * for a driver and those on their way.
 */

/** Statuses an order has before it is on its way. */
export const NOT_STARTED = ['created', 'pending', 'dispatched', 'assigned'];

export const ORDER_GROUPS = ['all', 'late', 'unassigned', 'en_route'];

/** Late: its scheduled time has passed and it has not started. */
export function isLate(order, now = new Date()) {
    const scheduled = order?.scheduled_at ? new Date(order.scheduled_at) : null;
    if (!scheduled || Number.isNaN(scheduled.getTime())) {
        return false;
    }
    return scheduled.getTime() < now.getTime() && (!order.status || NOT_STARTED.includes(order.status));
}

function idOf(order) {
    return order?.public_id ?? order?.id;
}

/**
 * The orders in each group, each order once per group.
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
        if (!seen.has(id)) {
            seen.add(id);
            all.push(order);
        }
    }

    const unassignedIds = new Set(unassigned.map(idOf));
    return {
        all,
        late: all.filter((order) => isLate(order, now)),
        unassigned: all.filter((order) => unassignedIds.has(idOf(order))),
        en_route: all.filter((order) => !unassignedIds.has(idOf(order))),
    };
}

/** What a row's left bar and status show, by group. */
export function toneOf(order, unassignedIds, now = new Date()) {
    if (isLate(order, now)) {
        return 'late';
    }
    return unassignedIds.has(idOf(order)) ? 'unassigned' : 'en_route';
}
