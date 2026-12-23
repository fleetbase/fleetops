import Service, { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { carrierMoney, orderDraft } from '../utils/carrier-format';

/**
 * Carriers in Fleet-Ops: the organization's accounts with them, what they would charge for an order, and the
 * bookings made with them. Everything is the server's; this keeps only the carrier somebody chose for an order
 * that does not exist yet, until it is created.
 */
export default class CarrierDispatchService extends Service {
    @service fetch;

    /** Goes up whenever a booking, an account or a rule changed, so that whatever shows them reads again. */
    @tracked version = 0;

    #chosen = new WeakMap();
    @tracked chosenVersion = 0;

    /** Why the carrier chosen for a new order did not take it, by the order's id: the order shows it until one does. */
    #failures = new Map();

    failureFor(orderId) {
        this.version;
        return orderId ? (this.#failures.get(orderId) ?? null) : null;
    }

    /** `failure`: `{ carrierName, reason }`, or null once the order is with a carrier or the dispatcher let it go. */
    setFailure(orderId, failure) {
        if (failure) {
            this.#failures.set(orderId, failure);
        } else {
            this.#failures.delete(orderId);
        }
        this.version++;
    }

    /** How many accounts can take a booking from Fleet-Ops; null until it was asked. */
    @tracked usable = null;
    #asking = null;

    changed() {
        this.version++;
        this.#asking = null;
        this.loadUsable();
    }

    /** Asks once whether any carrier can be booked, so that pages without one show nothing about carriers. */
    loadUsable() {
        this.#asking ??= this.page()
            .then((page) => {
                this.usable = (page.accounts ?? []).filter((account) => account.is_usable && (account.capabilities ?? []).includes('book')).length;
            })
            .catch(() => {
                this.usable = 0;
            });
        return this.#asking;
    }

    // Accounts

    page() {
        return this.fetch.get('fleet-ops/carriers');
    }

    saveAccount(data, id = null) {
        return id ? this.fetch.put(`fleet-ops/carriers/accounts/${id}`, data) : this.fetch.post('fleet-ops/carriers/accounts', data);
    }

    testAccount(id) {
        return this.fetch.post(`fleet-ops/carriers/accounts/${id}/test`);
    }

    removeAccount(id) {
        return this.fetch.delete(`fleet-ops/carriers/accounts/${id}`);
    }

    // Bookings

    bookings(filters = {}) {
        return this.fetch.get('fleet-ops/carriers/bookings', filters);
    }

    positions() {
        return this.fetch.get('fleet-ops/carriers/positions');
    }

    ofOrder(orderId) {
        return this.fetch.get(`fleet-ops/carriers/orders/${orderId}/bookings`);
    }

    cancel(bookingId) {
        return this.fetch.post(`fleet-ops/carriers/bookings/${bookingId}/cancel`);
    }

    refresh(bookingId) {
        return this.fetch.post(`fleet-ops/carriers/bookings/${bookingId}/refresh`);
    }

    // Quotes and booking

    /** What each carrier would charge: for an order that exists, or from the places of one still being written. */
    quotes(order) {
        if (order?.isNew || !order?.id) {
            return this.fetch.post('fleet-ops/carriers/quotes', { order: orderDraft(order) });
        }
        return this.fetch.get(`fleet-ops/carriers/orders/${order.id}/quotes`);
    }

    /**
     * Books a rate the quotes gave for this order, or (`service` + `seen`) a service at today's price.
     * A price that went up since rejects with `{ price_changed: true, offer, seen }` and books nothing.
     */
    book(orderId, data) {
        return this.fetch.post(`fleet-ops/carriers/orders/${orderId}/book`, data, { rawError: true });
    }

    // Rules

    rules() {
        return this.fetch.get('fleet-ops/carriers/rules');
    }

    saveRule(data, id = null) {
        return id ? this.fetch.put(`fleet-ops/carriers/rules/${id}`, { rule: data }) : this.fetch.post('fleet-ops/carriers/rules', { rule: data });
    }

    removeRule(id) {
        return this.fetch.delete(`fleet-ops/carriers/rules/${id}`);
    }

    approvals() {
        return this.fetch.get('fleet-ops/carriers/approvals');
    }

    approve(bookingId) {
        return this.fetch.post(`fleet-ops/carriers/bookings/${bookingId}/approve`, {}, { rawError: true });
    }

    skip(bookingId) {
        return this.fetch.post(`fleet-ops/carriers/bookings/${bookingId}/skip`);
    }

    /** What a rejected request said, whichever shape it came in. */
    reason(error, fallback = 'That did not work. Try again in a moment.') {
        return error?.errors?.[0] ?? error?.message ?? (typeof error === 'string' ? error : fallback);
    }

    // The carrier chosen for an order that is still being written

    chosenFor(order) {
        this.chosenVersion;
        return order ? (this.#chosen.get(order) ?? null) : null;
    }

    /** `choice`: `{ account, service, seen, carrierName, serviceName, quote, currency }`, or null for none. */
    choose(order, choice) {
        if (!order) {
            return;
        }
        if (choice) {
            this.#chosen.set(order, choice);
        } else {
            this.#chosen.delete(order);
        }
        this.chosenVersion++;
    }

    /**
     * Sends a newly created order to the carrier that was chosen while it was written. Resolves with
     * `{ booking }`, `{ changed: { offer, seen } }` when the price went up, `{ failed: reason }`, or null
     * when no carrier was chosen.
     */
    async bookChosen(draft, created) {
        const choice = this.chosenFor(draft);
        if (!choice) {
            return null;
        }
        this.choose(draft, null);
        try {
            const { booking } = await this.book(created.id, { account: choice.account, service: choice.service, seen: choice.seen });
            this.changed();
            return { booking, choice };
        } catch (error) {
            if (error?.price_changed) {
                const rate = error.offer?.rates?.[0];
                this.setFailure(created.id, {
                    carrierName: choice.carrierName,
                    reason: `It now asks ${carrierMoney(rate?.amount, rate?.currency)} instead of ${carrierMoney(error.seen, rate?.currency)}, so nothing was booked.`,
                });
                return { changed: { offer: error.offer, seen: error.seen }, choice };
            }
            const reason = this.reason(error);
            this.setFailure(created.id, { carrierName: choice.carrierName, reason });
            return { failed: reason, choice };
        }
    }
}
