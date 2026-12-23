import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import { clock, initials, toDate } from '../../../utils/order-dispatch';
import { isPickup, itemRows, minutesLine, proofsAt, proofTile, proofWanted } from '../../../utils/order-details';
import { itemTotals } from '../../../utils/item-quantity';

const ARRIVED = /arriv/;

/** One stop of an order, beside it: when, who, what, the proof, and what can be done about it. */
export default class OrderDetailsStopFlyoutComponent extends Component {
    @service store;
    @service orderActions;
    @service placeActions;
    @service abilities;
    @tracked history = [];

    constructor() {
        super(...arguments);
        this.loadHistory.perform();
    }

    get stop() {
        return this.args.stop;
    }

    get badge() {
        const { stop } = this;
        if (stop.completed) {
            return { label: isPickup(stop) ? 'Picked up' : 'Done', tone: 'ok' };
        }
        if (stop.mark === 'late') {
            return { label: stop.note, tone: 'critical' };
        }
        if (stop.noteTone === 'warn') {
            return { label: stop.note, tone: 'warn' };
        }
        return stop.isNext && this.args.order.started ? { label: 'Next', tone: 'info' } : null;
    }

    /** When the driver got there, from the stop's own history. */
    get arrivedAt() {
        const arrivals = this.history.filter((status) => ARRIVED.test(`${status.code ?? ''} ${status.status ?? ''}`.toLowerCase())).map((status) => toDate(status.created_at));
        return arrivals.filter(Boolean).sort((a, b) => a - b)[0] ?? null;
    }

    get times() {
        const { stop, arrivedAt } = this;
        const facts = stop.completed
            ? [
                  { key: 'arrived', label: 'Arrived', value: clock(arrivedAt) },
                  { key: 'window', label: 'Window', value: stop.window },
                  { key: 'done', label: 'Done', value: clock(stop.doneAt) },
                  { key: 'stayed', label: 'Time at stop', value: arrivedAt && stop.doneAt > arrivedAt ? minutesLine((stop.doneAt - arrivedAt) / 60000) : null },
              ]
            : [
                  { key: 'arrived', label: 'Arrived', value: clock(arrivedAt) },
                  { key: 'expected', label: 'Expected', value: arrivedAt ? null : stop.time },
                  { key: 'window', label: 'Window', value: stop.window },
                  { key: 'service', label: 'Time at stop', value: stop.serviceSeconds ? minutesLine(stop.serviceSeconds / 60) : null },
              ];
        return facts.filter(({ value }) => value);
    }

    get customer() {
        const { customer, customerName } = this.stop;
        return customer || customerName ? { record: customer, name: customerName ?? 'Customer', initials: initials(customerName) } : null;
    }

    get isOwnCustomer() {
        return Boolean(this.stop.customerTone);
    }

    get phone() {
        return this.stop.waypoint?.phone || this.stop.place?.phone || null;
    }

    get address() {
        return this.stop.address ?? this.stop.place?.address ?? null;
    }

    get items() {
        return itemRows(this.stop, this.args.stops);
    }

    get itemsLine() {
        return itemTotals(this.stop.items).line;
    }

    get proofs() {
        return proofsAt(this.stop, this.args.order, this.args.proofs).map(proofTile);
    }

    get proofLine() {
        const wanted = proofWanted(this.stop, this.args.order);
        if (this.stop.completed) {
            return wanted ? 'None was added.' : 'None.';
        }
        return wanted ? `None yet. The driver must add a ${wanted}.` : 'None yet. This stop does not need one.';
    }

    get trackingNumber() {
        return this.stop.waypoint?.tracking || null;
    }

    get note() {
        return this.stop.waypoint?.notes || null;
    }

    /** An activity goes to the stop the driver is at: only that one can be marked. */
    get canMark() {
        return !this.args.isClosed && !this.stop.completed && Boolean(this.args.order.started);
    }

    get labelId() {
        return this.stop.waypoint?.waypoint_public_id ?? null;
    }

    get isPickup() {
        return isPickup(this.stop);
    }

    /** The place's own record: its name, address and phone number are corrected from the stop. */
    get canEditPlace() {
        return Boolean(this.stop.place?.id) && this.abilities.can('fleet-ops update place');
    }

    @action editPlace() {
        return this.placeActions.modal.edit(this.stop.place);
    }

    @action viewLabel() {
        this.orderActions.viewLabel({ public_id: this.labelId });
    }

    @action editRoute() {
        this.args.onEditRoute ? this.args.onEditRoute() : this.orderActions.editRoute(this.args.order);
    }

    @task *loadHistory() {
        const { trackingNumberUuid } = this.stop;
        if (!trackingNumberUuid) {
            return;
        }
        try {
            const history = yield this.store.query('tracking-status', { tracking_number_uuid: trackingNumberUuid });
            this.history = [...history];
        } catch {
            // Its arrival is left out.
        }
    }
}
