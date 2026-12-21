import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { rawTimeout, task } from 'ember-concurrency';
import { initials } from '../../../utils/order-dispatch';

const TYPING_MS = 250;
const MOST = 40;
const OWN = 'own';
const FILTERS = [
    { key: 'all', label: 'All' },
    { key: 'vendor', label: 'Vendors' },
    { key: 'contact', label: 'People' },
    { key: 'carrier', label: 'Carriers' },
];
const KIND_NAMES = { vendor: 'Vendor', contact: 'Person', carrier: 'Carrier' };

/**
 * `Order::Details::AssignFacilitator`: who carries the order when the fleet does not. A carrier
 * is booked through its own service while the order is made, so an order that exists already can
 * only show which are connected.
 *
 * @arg order
 * @arg controller
 * @arg onClose
 */
export default class OrderDetailsAssignFacilitatorComponent extends Component {
    @service fetch;
    @service store;
    @service notifications;
    @service orderActions;
    @service vendorActions;
    @tracked found = null;
    @tracked chosenId = this.args.order.facilitator_uuid ?? OWN;
    @tracked filter = 'all';
    @tracked query = '';
    @tracked openOrders = {};

    constructor() {
        super(...arguments);
        this.load.perform();
        this.count.perform();
    }

    get currentId() {
        return this.args.order.facilitator_uuid ?? OWN;
    }

    /** Booked with a carrier: it is theirs until it is cancelled with them. */
    get isBooked() {
        return this.args.order.isIntegratedVendorOrder === true;
    }

    get filters() {
        return FILTERS.map((filter) => ({ ...filter, isOn: filter.key === this.filter }));
    }

    get rows() {
        const own = { id: OWN, name: 'Our own fleet', kind: OWN, line: 'You choose the driver and the vehicle' };
        const { facilitator, facilitator_uuid } = this.args.order;
        const found = (this.found ?? []).map((record) => this.#row(record));
        // The one it has shows even when the search did not bring it.
        const current = facilitator_uuid && facilitator && !this.query && !found.some(({ id }) => id === facilitator_uuid) ? [this.#row(facilitator)] : [];
        return [...(this.query ? [] : [own]), ...current, ...found]
            .filter(({ kind }) => this.filter === 'all' || kind === this.filter)
            .map((row) => ({ ...row, isChosen: row.id === this.chosenId, isCurrent: row.id === this.currentId, open: this.openOrders[row.id] }));
    }

    #row(record) {
        const kind = record.isIntegratedVendor ? 'carrier' : String(record.facilitator_type ?? record.constructor.modelName).includes('contact') ? 'contact' : 'vendor';
        return {
            id: record.id,
            record,
            name: record.name,
            kind,
            initials: initials(record.name),
            line: [KIND_NAMES[kind], kind === 'carrier' ? 'connected' : (record.phone ?? record.email)].filter(Boolean).join(' · '),
        };
    }

    get chosen() {
        return this.rows.find(({ isChosen }) => isChosen) ?? null;
    }

    get canAssign() {
        return Boolean(this.chosen && !this.chosen.isCurrent && this.chosen.kind !== 'carrier' && !this.isBooked);
    }

    get assignLabel() {
        const { chosen } = this;
        return !chosen || chosen.isCurrent ? 'Assign' : chosen.id === OWN ? 'Use our own fleet' : `Assign ${chosen.name}`;
    }

    @action choose(id) {
        this.chosenId = id;
        this.count.perform();
    }

    @action setFilter(key) {
        this.filter = key;
    }

    @action search(event) {
        this.query = event.target.value;
        this.load.perform(TYPING_MS);
    }

    @action create() {
        this.vendorActions.panel.create();
    }

    @task({ restartable: true }) *load(wait = 0) {
        if (wait) {
            yield rawTimeout(wait);
        }
        try {
            this.found = [...(yield this.store.query('facilitator', { query: this.query, limit: MOST }))];
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /** How many orders the chosen one is carrying now. */
    @task({ restartable: true }) *count() {
        const id = this.chosenId;
        if (id === OWN || this.openOrders[id] !== undefined) {
            return;
        }
        try {
            const { meta } = yield this.fetch.get('orders', { facilitator: id, active: 1, limit: 1 });
            this.openOrders = { ...this.openOrders, [id]: meta?.total ?? null };
        } catch {
            // Only said when it is known.
        }
    }

    @task({ drop: true }) *assign() {
        const { chosen } = this;
        const { order } = this.args;
        try {
            yield this.orderActions.assign(order, 'facilitator', chosen.record ?? null, `fleet-ops:${chosen.kind}`);
            this.notifications.success(chosen.record ? `${chosen.name} carries ${order.tracking ?? 'the order'}.` : 'Your own fleet carries the order.');
            this.args.onClose();
            this.args.controller?.refresh?.perform();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }
}
