import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import { carrierTime } from '../../../utils/carrier-format';

/**
 * N3 · The carriers' prices for an order that is being written, in a window beside the form. One is picked
 * and used; it is booked when the order is created. An account with a carrier is connected from here too, in
 * a sheet over the order, so that nobody has to leave what they were writing.
 *
 * `@resource` the order; `@onClose()`.
 */
export default class OrderFormCarrierFlyoutComponent extends Component {
    @service carrierDispatch;
    @service abilities;

    @tracked selected = null;
    /** The carriers that are installed, each with how many accounts it has. */
    @tracked installed = [];
    /** The accounts that can take a booking: shown while there are no prices to show yet. */
    @tracked accounts = [];
    @tracked isConnecting = false;
    /** The carrier whose account form is open. */
    @tracked connecting = null;
    /** Goes up when an account was connected, so that the prices are asked again. */
    @tracked round = 0;

    get canConnect() {
        return this.abilities.can('fleet-ops create carrier');
    }

    get hasAccounts() {
        return Boolean(this.carrierDispatch.usable);
    }

    /** The carriers need both ends of the trip before they can say a price. */
    get hasPlaces() {
        const payload = this.args.resource?.payload;
        const stops = [...(payload?.waypoints ?? [])];
        return Boolean((payload?.pickup && payload?.dropoff) || stops.length >= 2 || ((payload?.pickup || payload?.dropoff) && stops.length));
    }

    /** The list is open by itself while there is nothing else to do here. */
    get showsCarriers() {
        return this.canConnect && (this.isConnecting || !this.hasAccounts);
    }

    get carriers() {
        return this.installed.map((carrier) => ({
            ...carrier,
            line: [carrier.accounts ? `${carrier.accounts} connected` : 'Not connected', carrier.description].filter(Boolean).join(' · '),
        }));
    }

    @task({ restartable: true }) *findCarriers() {
        try {
            const page = yield this.carrierDispatch.page();
            this.installed = page.carriers ?? [];
            this.accounts = (page.accounts ?? []).filter((account) => account.is_usable);
        } catch {
            this.installed = [];
            this.accounts = [];
        }
    }

    @action toggleConnecting() {
        this.isConnecting = !this.isConnecting;
    }

    @action connect(carrier) {
        this.connecting = carrier;
    }

    @action closeConnect(saved) {
        this.connecting = null;
        if (saved) {
            this.isConnecting = false;
            this.carrierDispatch.changed();
            this.findCarriers.perform();
            this.round++;
        }
    }

    get chosen() {
        return this.carrierDispatch.chosenFor(this.args.resource);
    }

    get selectedKey() {
        return this.selected?.key ?? null;
    }

    get line() {
        const { selected } = this;
        if (selected) {
            return `${selected.offer.carrier_name} · ${selected.rate.service_name} · ${selected.cost}`;
        }
        if (!this.hasAccounts) {
            return 'Connect a carrier to see prices.';
        }
        return this.hasPlaces ? 'Choose one of the prices.' : 'Prices show once the order has a pickup and a drop-off.';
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
