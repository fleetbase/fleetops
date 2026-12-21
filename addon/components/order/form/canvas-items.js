import OrderFormPayloadComponent from './payload';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { quantityOf, setQuantity } from '../../../utils/item-quantity';
import { itemsOf, itemsWithoutStop, parseItemLines, sendItemTo } from '../../../utils/stop-items';

/**
 * F1 · What is moved: the items of one stop (`@stop`), or the whole order's under the stop each
 * goes to. A line opens to be edited where it is.
 *
 * `@resource`: the order. `@stops`: its stops, from `draftStops`.
 */
export default class OrderFormCanvasItemsComponent extends OrderFormPayloadComponent {
    @service currentUser;
    @tracked opened = null;
    /** `scan` or `paste`: the field under the buttons. */
    @tracked adding = null;
    @tracked pasted = '';

    get entities() {
        return this.args.resource.payload?.entities ?? [];
    }

    get isWhole() {
        return !this.args.stop;
    }

    get columnCount() {
        return this.isWhole ? 6 : 5;
    }

    get groups() {
        if (!this.isWhole) {
            const rows = this.rowsOf(itemsOf(this.args.stop, this.entities));
            return rows.length ? [{ key: 'stop', title: null, rows }] : [];
        }

        const groups = this.args.stops
            .map((stop) => ({ key: `stop-${stop.index}`, title: `${stop.label} · ${stop.name}`, rows: this.rowsOf(itemsOf(stop, this.entities)) }))
            .filter(({ rows }) => rows.length);
        const rest = this.rowsOf(itemsWithoutStop(this.args.stops, this.entities));
        return rest.length ? [...groups, { key: 'rest', title: groups.length ? 'No stop yet' : null, rows: rest }] : groups;
    }

    rowsOf(items) {
        return items.map((entity) => {
            const size = [entity.length, entity.width, entity.height].map((side) => Number(side) || 0);
            const value = Number(entity.declared_value) || 0;
            return {
                entity,
                name: entity.name || 'Item',
                quantity: `×${quantityOf(entity)}`,
                size: size.some(Boolean) ? `${size.join('×')} ${entity.dimensions_unit ?? 'cm'}` : '—',
                each: Number(entity.weight) ? `${entity.weight} ${entity.weight_unit ?? 'kg'}` : '—',
                value,
                currency: entity.currency ?? this.currency,
                barcode: entity.barcode || entity.sku || '—',
                isOpen: this.opened === entity,
            };
        });
    }

    get currency() {
        return this.entities[0]?.currency ?? this.currentUser.company?.currency ?? 'USD';
    }

    get openedQuantity() {
        return this.opened ? quantityOf(this.opened) : 1;
    }

    get openedStop() {
        return this.args.stops.find((stop) => itemsOf(stop, [this.opened]).length)?.index ?? '';
    }

    get templates() {
        return this.args.resource.order_config?.entities ?? [];
    }

    /** One that does not load leaves the icon under it. */
    @action dropPhoto({ target }) {
        target.remove();
    }

    /** A template with what it fills in: its type, size, weight and SKU. */
    get templateRows() {
        return this.templates.map((template) => {
            const size = [template.length, template.width, template.height].map((side) => Number(side) || 0);
            const facts = [
                template.type && template.type !== template.name ? template.type : null,
                size.some(Boolean) ? `${size.join('×')} ${template.dimensions_unit ?? 'cm'}` : null,
                Number(template.weight) ? `${template.weight} ${template.weight_unit ?? 'kg'}` : null,
                template.sku || null,
            ];
            return {
                template,
                name: template.name || template.type || 'Item',
                photo: template.photo_url || null,
                facts: facts.filter(Boolean).join(' · '),
                description: template.description,
            };
        });
    }

    /** A new item goes to the stop it is added at; one added for the whole order, to the only drop there is. */
    get defaultStop() {
        if (this.args.stop) {
            return this.args.stop;
        }
        const drops = this.args.stops.filter(({ isPickup, place }) => !isPickup && place);
        return drops.length === 1 ? drops[0] : null;
    }

    create(attributes = {}, quantity = 1) {
        const entity = this.store.createRecord('entity', { type: 'item', weight_unit: 'kg', dimensions_unit: 'cm', currency: this.currency, ...attributes });
        if (quantity > 1) {
            setQuantity(entity, quantity);
        }
        this.entities.pushObject(entity);
        if (this.defaultStop) {
            sendItemTo(entity, this.defaultStop);
        }
        return entity;
    }

    @action addItem() {
        this.adding = null;
        this.opened = this.create();
        this.requestServiceQuoteRefresh('entity.added');
    }

    @action addTemplate(template) {
        this.adding = null;
        this.create({ ...template, id: undefined });
        this.requestServiceQuoteRefresh('entity.added');
    }

    @action toggleAdding(kind) {
        this.adding = this.adding === kind ? null : kind;
    }

    /** A code scanned again is one more of the same. */
    @action scan(event) {
        if (event.key !== 'Enter') {
            return;
        }
        event.preventDefault();
        const code = event.target.value.trim();
        event.target.value = '';
        if (!code) {
            return;
        }
        const items = this.args.stop ? itemsOf(this.args.stop, this.entities) : this.entities;
        const known = items.find((entity) => entity.barcode === code || entity.sku === code);
        if (known) {
            setQuantity(known, quantityOf(known) + 1);
        } else {
            this.create({ name: code, barcode: code });
        }
        this.requestServiceQuoteRefresh('entity.added');
    }

    @action setPasted({ target }) {
        this.pasted = target.value;
    }

    get pastedItems() {
        return parseItemLines(this.pasted);
    }

    @action addPasted() {
        this.pastedItems.forEach(({ name, weight, quantity }) => this.create({ name, weight }, quantity));
        this.pasted = '';
        this.adding = null;
        this.requestServiceQuoteRefresh('entity.batch_added');
    }

    @action open(entity) {
        this.opened = this.opened === entity ? null : entity;
    }

    @action setField(entity, field, event) {
        this.setEntityQuoteField(entity, field, event?.target?.value ?? event);
    }

    @action setQuantity(entity, { target }) {
        setQuantity(entity, target.value);
        this.requestServiceQuoteRefresh('entity.quantity.changed');
    }

    @action setStop(entity, { target }) {
        sendItemTo(entity, target.value === '' ? null : this.args.stops[Number(target.value)]);
        this.requestServiceQuoteRefresh('entity.destination.changed');
    }

    /** The order may have no items at all. */
    @action removeEntity(entity) {
        if (this.opened === entity) {
            this.opened = null;
        }
        this.entities.removeObject(entity);
        this.requestServiceQuoteRefresh('entity.removed');
    }
}
