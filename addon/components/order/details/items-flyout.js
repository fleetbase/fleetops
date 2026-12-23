import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import { isPickup, itemGroups } from '../../../utils/order-details';
import { itemTotals } from '../../../utils/item-quantity';

const imageOf = (code) => (String(code).startsWith('data:') ? code : `data:image/png;base64,${code}`);

/** Everything an order carries, under the stop each item is for. */
export default class OrderDetailsItemsFlyoutComponent extends Component {
    @service store;
    @service abilities;
    @service entityActions;
    @service orderActions;
    @service notifications;
    @tracked opened = null;

    get groups() {
        return itemGroups(this.args.order, this.args.stops);
    }

    get entities() {
        return this.args.order.payload?.entities ?? [];
    }

    get totals() {
        return itemTotals(this.entities);
    }

    /** The currency the values are in, when it is one. */
    get currency() {
        const currencies = new Set(this.groups.flatMap(({ items }) => items.filter(({ value }) => value).map(({ currency }) => currency)));
        return currencies.size === 1 ? [...currencies][0] : null;
    }

    get hasValues() {
        return this.totals.value > 0;
    }

    get hasStates() {
        return this.groups.some(({ items }) => items.some(({ state }) => state));
    }

    get columns() {
        return 4 + Number(this.hasValues) + Number(this.hasStates);
    }

    /** The item opened below the table, or the first. */
    get item() {
        const items = this.groups.flatMap((group) => group.items);
        return items.find(({ entity }) => entity === this.opened) ?? null;
    }

    get barcode() {
        const code = this.item?.entity.barcode;
        return code ? imageOf(code) : null;
    }

    get reference() {
        const { entity } = this.item ?? {};
        return entity?.tracking ?? entity?.internal_id ?? entity?.public_id ?? null;
    }

    /** Where an item can go: with one place to deliver to there is nothing to choose. */
    get destinations() {
        const stops = this.args.stops.filter((stop) => stop.role === 'waypoint' && !isPickup(stop));
        return stops.map((stop) => ({ id: stop.place?.id, label: `${stop.label} · ${stop.name}` }));
    }

    get canUpdate() {
        return !this.args.isClosed && this.abilities.can('fleet-ops update order');
    }

    @action open(entity) {
        this.opened = this.opened === entity ? null : entity;
    }

    @action edit() {
        this.entityActions.modal.edit(this.item.entity);
    }

    get hasManyItems() {
        return this.groups.reduce((count, { items }) => count + items.length, 0) > 1;
    }

    @action printEvery() {
        this.orderActions.viewEveryLabel(this.args.order, 'items');
    }

    @action viewLabel() {
        this.entityActions.viewLabel(this.item.entity);
    }

    /** A new item is saved at once, then opened to be named. */
    @task({ drop: true }) *add(destination = null) {
        const { payload } = this.args.order;
        const entity = this.store.createRecord('entity', { payload_uuid: payload.id, destination_uuid: destination });
        try {
            yield entity.save();
            payload.entities.pushObject(entity);
            this.opened = entity;
            this.entityActions.modal.edit(entity);
        } catch (error) {
            entity.rollbackAttributes();
            this.notifications.serverError(error);
        }
    }
}
