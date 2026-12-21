/**
 * An order has one customer, for all of its stops, or one customer per stop. This is the
 * only place that keeps to that: `order.customer` goes to every stop until a stop is given
 * another, and then the stops say who theirs is and `order.customer` is who is billed (it is
 * what Ledger invoices).
 */

const idOf = (customer) => customer?.uuid ?? customer?.id ?? null;

const setAll = (record, values) => {
    if (typeof record.setProperties === 'function') {
        record.setProperties(values);
    } else {
        Object.assign(record, values);
    }
};

/** `contact` or `vendor`: a loaded customer calls itself `customer-vendor`. */
const typeOf = (customer) => {
    const type = String(customer?.customer_type || customer?.constructor?.modelName || '')
        .replace(/^.*:/, '')
        .replace(/^customer-?/, '');
    return type || 'contact';
};

/** What an order or a stop stores for its customer. */
export function customerFields(customer) {
    return {
        customer: customer ?? null,
        customer_uuid: idOf(customer),
        customer_type: customer ? `fleet-ops:${typeOf(customer)}` : null,
    };
}

const stopsOf = (order) => [...(order?.payload?.waypoints ?? [])];

/**
 * The customers of an order's stops, in the order of their first stop.
 *
 * @returns {Array<{ id: String, customer: Object, stops: Number[] }>} `stops`: stop numbers, from 1
 */
export function stopCustomers(order) {
    const customers = new Map();
    stopsOf(order).forEach((stop, index) => {
        const customer = stop.customer ?? order.customer;
        const id = idOf(customer);
        if (!id) {
            return;
        }
        if (!customers.has(id)) {
            customers.set(id, { id, customer, stops: [] });
        }
        customers.get(id).stops.push(index + 1);
    });
    return [...customers.values()];
}

/** Whether the order's stops are for different customers. */
export function hasCustomerPerStop(order) {
    return stopCustomers(order).length > 1;
}

/** Makes `customer` the order's one customer, at every stop. */
export function setOrderCustomer(order, customer) {
    setAll(order, customerFields(customer));
    stopsOf(order).forEach((stop) => setAll(stop, customerFields(customer)));
}

/** Who is billed when the stops have different customers; the stops keep theirs. */
export function setBillTo(order, customer) {
    setAll(order, customerFields(customer));
}

/**
 * Gives one stop its customer. The first customer of an order without one is everybody's.
 * With one customer left the order is theirs again; with several, whoever is billed stays,
 * unless no stop is theirs any more.
 */
export function setStopCustomer(order, stop, customer) {
    const next = customer ?? order.customer ?? null;
    if (!order.customer) {
        const others = stopsOf(order).filter((other) => other !== stop && other.customer);
        if (!others.length) {
            setOrderCustomer(order, next);
            return;
        }
    }

    setAll(stop, customerFields(next));
    settleCustomers(order);
}

/** Brings `order.customer` in line with the stops, after one was changed, added or removed. */
export function settleCustomers(order) {
    const customers = stopCustomers(order);
    if (!customers.length) {
        return;
    }
    const isStillOne = customers.some(({ id }) => id === idOf(order.customer));
    if (!isStillOne) {
        setBillTo(order, customers[0].customer);
    }
    stopsOf(order).forEach((stop) => {
        if (!stop.customer) {
            setAll(stop, customerFields(order.customer));
        }
    });
}
