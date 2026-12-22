import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { carrierMoney, carrierTime } from '../../utils/carrier-format';

const DONE = ['completed', 'canceled', 'cancelled'];

// a place named after its street says it once
const placeLine = (place) => [...new Set([place?.name, place?.street1 ?? place?.address].filter(Boolean))].join(', ') || '—';

/**
 * N5 · Sends orders that exist to a carrier: the order on top, what each carrier would charge under it, and
 * the Service Quote the one that is picked gives. Nothing is spent before Book. Several orders go one after
 * another, each with its own prices; one that has a driver, or is over, is left out.
 *
 * `@orders` the orders (one, or a selection); `@onClose()`; `@onBooked(order, booking)`.
 */
export default class CarrierSendComponent extends Component {
    @service carrierDispatch;
    @service notifications;
    @service customerActions;
    @service vendorActions;

    @tracked index = 0;
    @tracked selected = null;
    @tracked isBusy = false;
    /** A price that went up between asking and booking: `{ seen }`; `selected` is then the new price. */
    @tracked dearer = null;
    @tracked booked = 0;
    /** The number the carrier's driver is given at each stop, as the carriers were asked. */
    @tracked contacts = [];

    get all() {
        return [...(this.args.orders ?? [])].filter(Boolean);
    }

    get orders() {
        return this.all.filter((order) => !order.driver_assigned && !order.driver_assigned_uuid && !DONE.includes(order.status));
    }

    get order() {
        return this.orders[this.index] ?? null;
    }

    get isSeveral() {
        return this.orders.length > 1;
    }

    get title() {
        const { order } = this;
        if (!order) {
            return 'Send to a carrier';
        }
        return this.isSeveral ? `Send to a carrier · ${this.index + 1} of ${this.orders.length}` : `Send ${order.tracking ?? order.public_id ?? 'the order'} to a carrier`;
    }

    get leftOutLine() {
        const count = this.all.length - this.orders.length;
        if (!count) {
            return null;
        }
        return count === 1 ? '1 of the selected orders has a driver or is over, and is left out.' : `${count} of the selected orders have a driver or are over, and are left out.`;
    }

    get summary() {
        const { order } = this;
        const payload = order?.payload;
        const stops = [...(payload?.waypoints ?? [])];
        const first = payload?.pickup ?? stops[0]?.place ?? stops[0];
        const last = payload?.dropoff ?? stops[stops.length - 1]?.place ?? stops[stops.length - 1];
        const items = [...(payload?.entities ?? [])].length;
        const line = [
            stops.length > 2 ? `${stops.length} stops` : null,
            items ? `${items} ${items === 1 ? 'item' : 'items'}` : null,
            order?.scheduled_at ? `Scheduled ${carrierTime(order.scheduled_at)}` : null,
        ].filter(Boolean);
        return {
            line: line.join(' · '),
            ends: [
                { stop: 'Pickup', name: placeLine(first) },
                { stop: 'Drop-off', name: placeLine(last) },
            ],
            number: order?.tracking ?? order?.public_id ?? 'Order',
            status: order?.status ? String(order.status).replace(/_/g, ' ') : null,
            customer: order?.customer?.name ?? order?.customer_name ?? '',
        };
    }

    /** The stops with the number a driver would call: the carriers' answer names them, the order alone until then. */
    get stops() {
        const stops = this.contacts.length ? this.contacts : this.summary.ends;
        const last = stops.length - 1;
        return stops.map((stop, at) => {
            const asked = 'from' in stop;
            return {
                ...stop,
                name: stop.name ?? '—',
                mark: at === 0 ? 'P' : at === last ? 'D' : String(at),
                isMissing: asked && !stop.phone,
                line: asked ? (stop.phone ? `${stop.phone} · ${stop.whose}` : 'No phone number: add one to the place') : null,
            };
        });
    }

    get customer() {
        const customer = this.order?.customer;
        return customer?.id ? customer : null;
    }

    @action viewCustomer() {
        const { customer } = this;
        const type = String(customer?.customer_type ?? customer?.constructor?.modelName ?? '');
        return (type.includes('vendor') ? this.vendorActions : this.customerActions).panel.view(customer);
    }

    get selectedKey() {
        return this.selected?.key ?? null;
    }

    get dearerLine() {
        const { dearer, selected } = this;
        return dearer && selected ? `${selected.offer.carrier_name} now asks ${selected.cost} instead of ${carrierMoney(dearer.seen, selected.rate.currency)}. Nothing was booked.` : null;
    }

    get footLine() {
        if (!this.order) {
            return this.booked ? `${this.booked} sent to a carrier.` : '';
        }
        return this.isSeveral && this.booked ? `${this.booked} sent so far. Nothing is spent before you book.` : 'Nothing is spent before you book.';
    }

    get laterLabel() {
        if (!this.order) {
            return 'Close';
        }
        return this.isSeveral ? 'Skip this order' : 'Not now';
    }

    get bookLabel() {
        const { selected } = this;
        if (!selected) {
            return 'Book';
        }
        return this.dearer ? `Book at ${selected.cost}` : `Book with ${selected.offer.carrier_name}`;
    }

    /** The cheapest is picked until somebody picks another; a price that went up stays the one in question. */
    @action loaded(rows, refusals, contacts = []) {
        this.contacts = contacts;
        if (this.dearer) {
            return;
        }
        this.selected = rows.find((row) => row.key === this.selected?.key) ?? rows[0] ?? null;
    }

    @action select(row) {
        this.selected = row;
        this.dearer = null;
    }

    @action close() {
        this.args.onClose?.();
    }

    /** The next order, or the end. */
    advance() {
        this.selected = null;
        this.dearer = null;
        this.contacts = [];
        if (this.index + 1 < this.orders.length) {
            this.index++;
        } else {
            this.close();
        }
    }

    @action later() {
        if (this.order && this.isSeveral) {
            this.advance();
        } else {
            this.close();
        }
    }

    @action async book() {
        const { order, selected } = this;
        if (!order || !selected) {
            return;
        }
        this.isBusy = true;
        try {
            const { booking } = await this.carrierDispatch.book(order.id, { account: selected.offer.account, rate: selected.rate });
            this.booked++;
            this.notifications.success(`${order.public_id ?? 'The order'} is sent to ${selected.offer.carrier_name}.`);
            this.carrierDispatch.changed();
            this.args.onBooked?.(order, booking);
            order.reload?.();
            this.advance();
        } catch (error) {
            const rate = error?.offer?.rates?.[0];
            if (error?.price_changed && rate) {
                // the new price takes the place of the old one, and is booked only on another yes
                this.dearer = { seen: error.seen };
                this.selected = {
                    key: `${error.offer.account}:${rate.service}`,
                    offer: error.offer,
                    rate,
                    cost: carrierMoney(rate.amount, rate.currency),
                    quote: carrierMoney(rate.customer_price, rate.currency),
                    margin: carrierMoney(rate.margin, rate.currency),
                };
            } else {
                this.notifications.error(this.carrierDispatch.reason(error));
            }
        } finally {
            this.isBusy = false;
        }
    }
}
