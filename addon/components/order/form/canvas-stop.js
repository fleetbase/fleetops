import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { hasCustomerPerStop, setStopCustomer, stopCustomers } from '../../../utils/order-customers';
import { itemTotals } from '../../../utils/item-quantity';
import { itemsOf } from '../../../utils/stop-items';
import { timeOnDay } from '../../../utils/route-plan';
import { podOptions } from '../../../utils/fleet-ops-options';
import { clock } from './canvas-schedule';

/**
 * F1 · A stop, beside the sheet: its place, customer, contact and time, items, proof and note.
 * A pickup or drop-off address (`stop.slot`) has only what the order keeps for it: the place,
 * the order's customer, the delivery window and the items.
 *
 * - `@stop`, `@stops`: from `draftStops`; `@resource`: the order
 * - `@onPlace(stop, place)`, `@onPick(stop)`, `@onEditPlace(place)`, `@onChanged()`: a time changed
 * - `@itemsLock`: why the items stay; `@isFixed`: it cannot be taken off; `@was`, `@wasKey`: changes, and its part of their keys
 * - `@onType(stop, type)`, `@onDuplicate(stop)`, `@onRemove(stop)`, `@onClose`
 */
export default class OrderFormCanvasStopComponent extends Component {
    @service location;
    @service orderCreation;

    get order() {
        return this.args.resource;
    }

    /**
     * Parts an order type's presentation profile leaves out (`hidden.fields`): `customer`, `pod`
     * (proof here) and `stop-items`.
     */
    get hides() {
        const hidden = this.args.hiddenFields ?? [];
        return { customer: hidden.includes('customer'), proof: hidden.includes('pod'), items: hidden.includes('stop-items') };
    }

    get record() {
        return this.args.stop.record;
    }

    wasKey = (field) => `${this.args.wasKey}:${field}`;

    get addressLine() {
        const place = this.args.stop.place;
        const line = place?.address || [place?.street1, place?.city, place?.country].filter(Boolean).join(', ');
        return line && line !== this.args.stop.name ? line : null;
    }

    get customer() {
        return this.record?.customer ?? this.order.customer ?? null;
    }

    /** Whom this stop goes back to: the order's customer, or the others' when this one is billed. */
    get otherCustomer() {
        if (!hasCustomerPerStop(this.order)) {
            return null;
        }
        const own = this.customer?.uuid ?? this.customer?.id;
        return stopCustomers(this.order).find(({ id }) => id !== own)?.customer ?? null;
    }

    get contacts() {
        const place = this.args.stop.place;
        return [
            { label: 'Contact', value: place?.vendor_name || this.customer?.name },
            { label: 'Phone', value: place?.phone || this.customer?.phone },
        ].filter(({ value }) => value);
    }

    /** A stop keeps its own window; the drop-off address has the order's. */
    get windowRecord() {
        return this.record ?? (this.args.stop.slot === 'dropoff' ? this.order : null);
    }

    get earliest() {
        return clock(this.windowRecord?.time_window_start);
    }

    get latest() {
        return clock(this.windowRecord?.time_window_end);
    }

    get minutes() {
        const seconds = Number(this.record?.service_time);
        return seconds > 0 ? Math.round(seconds / 60) : '';
    }

    get orderItems() {
        return itemTotals(this.order.payload?.entities);
    }

    get items() {
        return itemTotals(itemsOf(this.args.stop, this.order.payload?.entities));
    }

    /** A pickup nothing is dropped at shows what is collected there for the other stops. */
    get isCollecting() {
        return this.args.stop.isPickup && this.items.count === 0;
    }

    get dropCount() {
        return this.args.stops.filter(({ isPickup }) => !isPickup).length;
    }

    get proofMethods() {
        return podOptions;
    }

    get proofNote() {
        const { pod_required: required, pod_method: method } = this.order;
        const asked = required ? podOptions.find(({ value }) => value === method)?.label?.toLowerCase() : null;
        return asked ? `The order asks for ${asked === 'sms' ? 'an SMS' : `a ${asked}`}` : 'The order asks for none';
    }

    @action setPlace(place) {
        this.args.onPlace(this.args.stop, place);
    }

    @action setCustomer(customer) {
        setStopCustomer(this.order, this.record, customer);
    }

    @action setTime(key, { target }) {
        this.windowRecord.set(key, timeOnDay(target.value, this.order.scheduled_at ?? new Date()));
        this.args.onChanged?.();
    }

    @action setMinutes({ target }) {
        const minutes = Number(target.value);
        this.record.set('service_time', minutes > 0 ? Math.round(minutes * 60) : null);
        this.args.onChanged?.();
    }

    @action setProof({ target }) {
        this.record.setProperties({ pod_method: target.value || null, pod_required: Boolean(target.value) });
    }
}
