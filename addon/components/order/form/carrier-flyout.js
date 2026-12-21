import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { carrierTime } from '../../../utils/carrier-format';

/**
 * N3 · The carriers' prices for an order that is being written, in a window beside the form. One is picked
 * and used; it is booked when the order is created.
 *
 * `@resource` the order; `@onClose()`.
 */
export default class OrderFormCarrierFlyoutComponent extends Component {
    @service carrierDispatch;

    @tracked selected = null;

    get chosen() {
        return this.carrierDispatch.chosenFor(this.args.resource);
    }

    get selectedKey() {
        return this.selected?.key ?? null;
    }

    get line() {
        const { selected } = this;
        return selected ? `${selected.offer.carrier_name} · ${selected.rate.service_name} · ${selected.cost}` : 'Choose one of the prices.';
    }

    get useLabel() {
        return this.selected ? `Use ${this.selected.offer.carrier_name}` : 'Use';
    }

    /** The one already chosen stays chosen while it is still offered; else the cheapest. */
    @action loaded(rows) {
        const { chosen } = this;
        const key = this.selected?.key ?? (chosen ? `${chosen.account}:${chosen.service}` : null);
        this.selected = rows.find((row) => row.key === key) ?? rows[0] ?? null;
    }

    @action select(row) {
        this.selected = row;
    }

    @action use() {
        const { offer, rate } = this.selected;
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
        // a carrier takes it: nobody of one's own is assigned, offered it or put in between
        order.setProperties({ driver_assigned: null, vehicle_assigned: null, facilitator: null, adhoc: false });
        this.args.onClose?.();
    }
}
