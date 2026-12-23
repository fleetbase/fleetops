import Service, { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';

/**
 * Figures a customer's or contact's details show in more than one place (the sheet header, its
 * section rail and its overview): read once per record and shared.
 *
 * Reading is what loads: a getter asks for a figure, gets `undefined` (or the last known one)
 * at once, and renders again when it arrives. One that cannot be read stays `null`.
 */
export default class ContactSummaryService extends Service {
    @service abilities;
    @service fetch;
    @service store;
    @tracked values = {};

    #requested = new Set();

    /**
     * @param {Object} contact
     * @param {String} name Names the figure within the record
     * @param {Function} load Fetches it; called once until `refresh`
     * @returns {*} The figure, `undefined` while it loads
     */
    read(contact, name, load) {
        const id = contact?.id;
        if (!id) {
            return undefined;
        }

        const key = `${id}:${name}`;
        if (!this.#requested.has(key)) {
            this.#requested.add(key);
            this.#load(key, load);
        }

        return this.values[key];
    }

    /** Read a record's figures again, keeping the ones shown until the new ones arrive. */
    refresh(contact) {
        const prefix = `${contact?.id}:`;
        this.#requested = new Set([...this.#requested].filter((key) => !key.startsWith(prefix)));
        this.values = { ...this.values };
    }

    /**
     * A contact's orders at a glance: the first open ones, how many are open and how many there are.
     *
     * @param {Object} contact
     * @param {String} role `customer` (orders placed for them) or `facilitator` (orders they handle)
     * @returns {{open: Array, openCount: Number, total: Number}|null|undefined} null without permission to list orders
     */
    orders(contact, role) {
        if (!this.canListOrders) {
            return null;
        }

        return this.read(contact, `orders:${role}`, async () => {
            const [open, all] = await Promise.all([
                this.store.query('order', { [role]: contact.id, open: 1, limit: 3, sort: '-created_at' }),
                this.store.query('order', { [role]: contact.id, limit: 1 }),
            ]);

            return { open: open.slice(), openCount: open.meta?.total ?? open.length, total: all.meta?.total ?? all.length };
        });
    }

    /** The vendors a contact is personnel of, with their role there. */
    vendors(contact) {
        return this.read(contact, 'vendors', async () => {
            const { vendors } = await this.fetch.get(`contacts/${contact.id}/vendors`);

            return vendors ?? [];
        });
    }

    get canListOrders() {
        return this.abilities.can('fleet-ops list order');
    }

    async #load(key, load) {
        let value = null;
        try {
            value = (await load()) ?? null;
        } catch {
            // Not readable (no permission, offline): the figure is left out.
        }

        if (!this.isDestroying && !this.isDestroyed) {
            this.values = { ...this.values, [key]: value };
        }
    }
}
