/** Where the customers list lives; its details, new and edit routes are nested under it. */
export const CUSTOMERS_ROUTE = 'console.fleet-ops.management.customers.index';

/**
 * Customers used to be a tab of Contacts (`management.contacts.customers`). Its
 * routes stay in the router map and send every old link, bookmark and saved
 * tab here, with the query string it carried.
 *
 * @param {Object} hostRouter
 * @param {Transition} transition
 * @param {String} [child] e.g. `details`
 * @param {...*} params The child route's dynamic segments
 * @returns {Transition}
 */
export default function redirectToCustomers(hostRouter, transition, child, ...params) {
    const route = child ? `${CUSTOMERS_ROUTE}.${child}` : CUSTOMERS_ROUTE;
    const queryParams = { ...(transition?.to?.queryParams ?? {}) };

    return hostRouter.replaceWith(route, ...params, { queryParams });
}

/**
 * The record id an old customer route was opened with: from its URL, where the
 * model is the route's own params, or from the record it was linked with.
 *
 * @param {Object|String} model
 * @returns {String|undefined}
 */
export function customerId(model) {
    return typeof model === 'string' ? model : (model?.public_id ?? model?.id);
}
