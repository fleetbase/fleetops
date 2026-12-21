import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { carrierMoney, carrierTime } from '../../../utils/carrier-format';

const SHORT_LIST = 3;

/**
 * P1 · A carrier instead of a driver of one's own, in the order form's assign step: the three best prices in
 * the list, and every price side by side in a sheet (P2). The carrier that is chosen is booked when the order
 * is created, at the price that was seen or less.
 *
 * `@resource` the order; `@onChosen()` after a carrier was chosen or dropped.
 */
export default class OrderFormCanvasCarriersComponent extends Component {
    @service carrierDispatch;
    @service abilities;

    @tracked isOpen = false;
    @tracked isComparing = false;

    limit = SHORT_LIST;

    constructor() {
        super(...arguments);
        this.carrierDispatch.loadUsable();
    }

    get isShown() {
        return Boolean(this.carrierDispatch.usable) && this.abilities.can('fleet-ops book-with carrier') && !this.args.resource?.adhoc;
    }

    get chosen() {
        return this.carrierDispatch.chosenFor(this.args.resource);
    }

    get chosenKey() {
        return this.chosen ? `${this.chosen.account}:${this.chosen.service}` : null;
    }

    get chosenLine() {
        const { chosen } = this;
        if (!chosen) {
            return null;
        }
        return [`Service Quote ${carrierMoney(chosen.quote, chosen.currency)}`, chosen.arrives ? `arrives ${chosen.arrives}` : null].filter(Boolean).join(' · ');
    }

    /** The carriers need both ends of the trip before they can say a price. */
    get hasPlaces() {
        const payload = this.args.resource?.payload;
        const stops = [...(payload?.waypoints ?? [])];
        return Boolean((payload?.pickup && payload?.dropoff) || stops.length >= 2 || ((payload?.pickup || payload?.dropoff) && stops.length));
    }

    @action toggle() {
        this.isOpen = !this.isOpen;
    }

    @action compare() {
        this.isComparing = true;
    }

    @action closeCompare() {
        this.isComparing = false;
    }

    @action pick({ offer, rate }) {
        const order = this.args.resource;
        this.carrierDispatch.choose(order, {
            account: offer.account,
            service: rate.service,
            seen: rate.amount,
            quote: rate.customer_price,
            currency: rate.currency,
            carrierName: offer.carrier_name,
            serviceName: rate.service_name,
            logo: offer.logo,
            arrives: carrierTime(rate.arrives_at),
        });
        // a carrier takes it: nobody of one's own is assigned
        order.set('driver_assigned', null);
        order.set('vehicle_assigned', null);
        this.isComparing = false;
        this.isOpen = false;
        this.args.onChosen?.();
    }

    @action drop() {
        this.carrierDispatch.choose(this.args.resource, null);
        this.args.onChosen?.();
    }
}
