import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { rawTimeout, task } from 'ember-concurrency';
import { driverRow, filterRows, firstChoice, vehicleRow } from '../../../utils/assign-candidates';
import { initials } from '../../../utils/order-dispatch';
import CandidateLayer from '../../../utils/candidate-layer';

const TYPING_MS = 250;

/** What differs between giving the order to a driver and to a vehicle. */
const KINDS = {
    driver: {
        title: 'Assign a driver',
        relation: 'driver_assigned',
        placeholder: 'Name, phone or plate',
        permission: 'fleet-ops assign-driver-for order',
        none: 'No driver yet',
        noneFound: 'No drivers yet. Add them under Resources, Drivers.',
        row: driverRow,
        filters: [
            { key: 'all', label: 'Closest first' },
            { key: 'free', label: 'Free now' },
            { key: 'fits', label: 'Can do it' },
        ],
    },
    vehicle: {
        title: 'Assign a vehicle',
        relation: 'vehicle_assigned',
        placeholder: 'Plate, make or type',
        permission: 'fleet-ops update order',
        none: 'Uses the driver’s vehicle',
        noneFound: 'No vehicles yet. Add them under Resources, Vehicles.',
        row: vehicleRow,
        filters: [
            { key: 'all', label: 'Closest first' },
            { key: 'fits', label: 'Fits this order' },
            { key: 'free', label: 'Free now' },
        ],
    },
};

/**
 * `Order::Details::AssignFlyout`: who takes the order (Round 4, board 3). Everyone who could is
 * in the list and on the map: how far they are from the first stop, what they carry, until when
 * they work, and what does not fit. The chosen one opens, the others stay one line.
 *
 * @arg what `driver` or `vehicle`
 * @arg order
 * @arg controller The details controller, for the map
 * @arg onOffer Opens the offer to drivers nearby
 * @arg onClose
 */
export default class OrderDetailsAssignFlyoutComponent extends Component {
    @service fetch;
    @service store;
    @service mapManager;
    @service notifications;
    @service orderActions;
    @tracked rows = null;
    @tracked chosenId = null;
    @tracked filter = 'all';
    @tracked query = '';

    #layer = new CandidateLayer(this.mapManager, this.args.controller);
    #start = null;

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    willDestroy() {
        super.willDestroy(...arguments);
        this.#layer.clear();
    }

    get kind() {
        return KINDS[this.args.what];
    }

    get isDriver() {
        return this.args.what === 'driver';
    }

    /** An order somebody has is not offered to others: they come off it first. */
    get canOffer() {
        return this.isDriver && !this.current;
    }

    get current() {
        return this.args.order[this.kind.relation] ?? null;
    }

    get currentFirstName() {
        const { current } = this;
        return this.isDriver ? String(current?.name ?? '').split(' ')[0] : null;
    }

    get filters() {
        return this.kind.filters.map((filter) => ({ ...filter, isOn: filter.key === this.filter }));
    }

    get shown() {
        return filterRows(this.rows ?? [], this.filter).map((row) => ({
            ...row,
            initials: this.isDriver ? initials(row.name) : null,
            isChosen: row.id === this.chosenId,
            isCurrent: row.id === this.current?.id,
        }));
    }

    get chosen() {
        return this.shown.find(({ isChosen }) => isChosen) ?? null;
    }

    get emptyLine() {
        if (!this.rows) {
            return this.load.isRunning ? null : 'The list could not be loaded.';
        }
        if (this.shown.length) {
            return null;
        }
        return this.rows.length ? 'Nobody here fits that filter.' : this.query ? `Nothing found for “${this.query}”.` : this.kind.noneFound;
    }

    get assignLabel() {
        const { chosen } = this;
        return chosen ? (chosen.isCurrent ? `${chosen.firstName} has it` : `Assign ${chosen.firstName}${chosen.canDo ? '' : ' anyway'}`) : 'Assign';
    }

    /** Taking a driver off an order that is already out is asked first; before that it is one click. */
    get removeLabel() {
        return this.isDriver ? `Take ${this.currentFirstName} off` : 'Use the driver’s';
    }

    @action choose(id) {
        this.chosenId = id;
        this.draw();
    }

    @action setFilter(key) {
        this.filter = key;
        if (!this.chosen) {
            this.chosenId = firstChoice(this.shown, this.current?.id);
        }
        this.draw();
    }

    @action search(event) {
        this.query = event.target.value;
        this.load.perform(TYPING_MS);
    }

    draw() {
        this.#layer.draw(this.shown, this.chosenId, this.#start, { skip: this.args.order.driver_assigned?.id, onChoose: this.choose });
    }

    @task({ restartable: true }) *load(wait = 0) {
        if (wait) {
            yield rawTimeout(wait);
        }
        try {
            const { needs, candidates } = yield this.fetch.get(`orders/${this.args.order.id}/candidates`, { for: `${this.args.what}s`, query: this.query });
            const now = new Date();
            this.#start = needs?.start ?? null;
            this.rows = candidates.map((candidate) => this.kind.row(candidate, needs ?? {}, now));
            if (!this.chosen) {
                this.chosenId = firstChoice(this.shown, this.current?.id);
            }
            this.draw();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task({ drop: true }) *assign() {
        const { chosen, kind } = this;
        try {
            const record = this.store.peekRecord(this.args.what, chosen.id) ?? (yield this.store.findRecord(this.args.what, chosen.id));
            yield this.orderActions.assign(this.args.order, kind.relation, record);
            this.notifications.success(`${chosen.name} has ${this.args.order.tracking ?? 'the order'}.`);
            this.args.onClose();
            this.args.controller?.refresh?.perform();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task({ drop: true }) *remove() {
        const { order } = this.args;
        if (this.isDriver && (order.dispatched || order.started)) {
            this.orderActions.unassignDriver(order);
            return;
        }
        try {
            yield this.orderActions.assign(order, this.kind.relation, null);
            this.args.onClose();
            this.args.controller?.refresh?.perform();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }
}
