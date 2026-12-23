import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { carrierMoney } from '../../../utils/carrier-format';

/**
 * N3 · "Send to a carrier" among the new order's options: a switch that opens the carriers' prices in a
 * window beside the form, and holds the one that was chosen. The carrier is booked when the order is created,
 * at the price that was seen or less.
 *
 * `@resource` the order; `@isOpen` whether the window is open; `@onOpen()`; `@onClose()`.
 */
export default class OrderFormCanvasCarriersComponent extends Component {
    @service carrierDispatch;
    @service abilities;

    constructor() {
        super(...arguments);
        this.carrierDispatch.loadUsable();
    }

    get canBook() {
        return this.abilities.can('fleet-ops book-with carrier');
    }

    get canConnect() {
        return this.abilities.can('fleet-ops create carrier');
    }

    get hasAccounts() {
        return Boolean(this.carrierDispatch.usable);
    }

    /** With no account yet the row still opens for somebody who may connect one, right from the order. */
    get isShown() {
        return this.canBook && (this.hasAccounts || (this.carrierDispatch.usable === 0 && this.canConnect));
    }

    /** Somebody who may book, and may not connect, sees that carriers exist before one is connected. */
    get isMissing() {
        return this.carrierDispatch.usable === 0 && this.canBook && !this.canConnect;
    }

    get chosen() {
        return this.carrierDispatch.chosenFor(this.args.resource);
    }

    get isOn() {
        return Boolean(this.chosen) || Boolean(this.args.isOpen);
    }

    /** The carriers need both ends of the trip before they can say a price. */
    get hasPlaces() {
        const payload = this.args.resource?.payload;
        const stops = [...(payload?.waypoints ?? [])];
        return Boolean((payload?.pickup && payload?.dropoff) || stops.length >= 2 || ((payload?.pickup || payload?.dropoff) && stops.length));
    }

    get isDisabled() {
        return this.abilities.cannot('fleet-ops create order') || (this.hasAccounts && !this.hasPlaces && !this.isOn);
    }

    get chosenCost() {
        return this.chosen ? carrierMoney(this.chosen.seen, this.chosen.currency) : null;
    }

    get hint() {
        const { chosen } = this;
        if (chosen) {
            return `${chosen.carrierName} · ${chosen.serviceName} · ${this.chosenCost}`;
        }
        if (!this.hasAccounts) {
            return 'No carrier is connected yet. Connect one from here.';
        }
        return this.hasPlaces ? 'Compare what the carriers would charge.' : 'Set where it goes from and to first.';
    }

    get chosenLine() {
        const { chosen } = this;
        return chosen ? [`Service Quote ${carrierMoney(chosen.quote, chosen.currency)}`, chosen.arrives ? `arrives ${chosen.arrives}` : null].filter(Boolean).join(' · ') : null;
    }

    @action toggle(isOn) {
        if (isOn) {
            this.args.onOpen?.();
            return;
        }
        this.carrierDispatch.choose(this.args.resource, null);
        if (this.args.isOpen) {
            this.args.onClose?.();
        }
    }

    @action noop() {}
}
