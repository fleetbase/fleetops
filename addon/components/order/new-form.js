import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { schedule } from '@ember/runloop';
import isNotEmpty from '@fleetbase/ember-core/utils/is-not-empty';
import { itemTotals } from '../../utils/item-quantity';
import { setOrderCustomer } from '../../utils/order-customers';
import { draftStops } from '../../utils/stop-items';
import { draftAttributes, kindsFor } from '../../utils/create-draft';

const ALWAYS_OPEN = ['order', 'route'];

/**
 * `Order::NewForm` — the new order on the canvas (F1): who, the route and how it is handled in
 * view; the rest on one line each. A stop and the items open beside the sheet, and the map
 * behind it draws the route and is where places are picked and moved.
 *
 * Sections reuse the classic form's components: same data, same actions, same registries. An
 * order type with an extension presentation profile keeps the profile's own form layout.
 *
 * - `@resource`: the draft order
 * - `@controller`: the new order controller
 * - `@onCreate(order)`: create the order
 * - `@isCreating`
 */
export default class OrderNewFormComponent extends Component {
    @service orderPresentation;
    @service orderValidation;
    @service orderCreation;
    @service notifications;
    @service store;
    @service abilities;
    @tracked customFields;
    /** Beside the sheet: `{ kind: 'stop', stop }`, `{ kind: 'items' }` or `{ kind: 'create' }`, one at a time. */
    @tracked flyout = null;
    /** The one section that is open. */
    @tracked section = null;
    /** Multiple stops, rather than a pickup and a drop-off. */
    @tracked isMultiple = this.waypoints.length > 0;
    routeForm = null;

    constructor() {
        super(...arguments);
        if (this.args.controller) {
            this.args.controller.form = this;
        }
    }

    willDestroy() {
        super.willDestroy(...arguments);
        if (this.args.controller?.form === this) {
            this.args.controller.form = null;
        }
    }

    get order() {
        return this.args.resource;
    }

    get profile() {
        return this.orderPresentation.profileFor(this.order);
    }

    get payload() {
        return this.order?.payload;
    }

    get waypoints() {
        return this.payload?.waypoints ?? [];
    }

    get stops() {
        return draftStops(this.order, this.isMultiple);
    }

    get startsAt() {
        return this.stops[0]?.place ?? null;
    }

    get items() {
        return itemTotals(this.payload?.entities);
    }

    get itemsLine() {
        return this.items.count ? this.items.line : 'None';
    }

    get isItemsOpen() {
        return this.flyout?.kind === 'items';
    }

    get missingCustomFields() {
        const manager = this.customFields;
        if (!manager || typeof manager.validateRequired !== 'function') {
            return [];
        }
        try {
            const { missing = [] } = manager.validateRequired() ?? {};
            return missing.map((item) => item.label ?? item.name ?? item.field?.label ?? item.customField?.label ?? 'a required field');
        } catch {
            return [];
        }
    }

    get customFieldGroups() {
        return this.order?.order_config ? (this.customFields?.customFieldGroups ?? []) : [];
    }

    get customFieldsTitle() {
        const [group, ...others] = this.customFieldGroups;
        return others.length ? 'Custom fields' : (group?.name ?? 'Custom fields');
    }

    get customFieldsNeed() {
        const count = this.missingCustomFields.length;
        return count ? `${count} required` : null;
    }

    get customFieldsLine() {
        const count = this.customFieldGroups.reduce((total, group) => total + (group.customFields?.length ?? 0), 0);
        return `${count} ${count === 1 ? 'field' : 'fields'}`;
    }

    get selectedQuote() {
        const override = this.orderCreation.getServiceQuoteOverride?.(this.order);
        if (override?.mode === 'locked' && override.quote) {
            return override.quote;
        }
        const uuid = this.order?.service_quote_uuid;
        return uuid ? (this.store.peekAll('service-quote').find((quote) => quote.uuid === uuid || quote.id === uuid) ?? null) : null;
    }

    /** What still has to be filled in before the order can be created, each with where it is. */
    get required() {
        const items = [];
        if (!isNotEmpty(this.order?.order_config_uuid) || !isNotEmpty(this.order?.type)) {
            items.push({ label: 'Order type', section: 'order' });
        }
        if (this.isMultiple && this.waypoints.length < 2) {
            items.push({ label: this.waypoints.length ? 'A second stop' : 'The first stop', section: 'route' });
        }
        for (const stop of this.stops) {
            if (!isNotEmpty(stop.place)) {
                items.push({ label: stop.slot ? stop.name : `A place for stop ${stop.label}`, section: 'route' });
            }
        }
        for (const label of this.missingCustomFields) {
            items.push({ label, section: 'custom' });
        }
        if (this.order?.pod_required && !this.order?.pod_method) {
            items.push({ label: 'Proof method', section: 'order' });
        }
        return items;
    }

    get requiredLine() {
        const { required } = this;
        return required.length ? `${required.length} left: ${required.map(({ label }, index) => (index ? label.charAt(0).toLowerCase() + label.slice(1) : label)).join(', ')}` : null;
    }

    get warningLine() {
        const stop = this.stops.find(({ place }) => place?.hasInvalidCoordinates);
        return stop ? `${stop.name} is not on the map yet` : null;
    }

    get canCreate() {
        return !this.required.length && this.orderValidation.validate(this.order, this.customFields) && !this.args.isCreating;
    }

    /** A carrier dispatches its own orders. */
    get isDispatched() {
        return Boolean(this.order?.dispatched) && !this.order?.facilitator?.isIntegratedVendor;
    }

    @action setCustomFields(manager) {
        this.customFields = manager;
    }

    @action setRouteForm(form) {
        this.routeForm = form;
    }

    @action setMode(isMultiple) {
        this.isMultiple = isMultiple;
    }

    /** Its caller says what went wrong. */
    @action useOrder(order, parts) {
        return this.routeForm?.copyFrom(order, parts);
    }

    @action openStop(stop) {
        this.flyout = this.flyout?.kind === 'stop' && this.flyout.stop === stop ? null : { kind: 'stop', stop };
    }

    @action toggleItems() {
        this.flyout = this.isItemsOpen ? null : { kind: 'items' };
    }

    /** Back to the stop something was being made for, or to the sheet. */
    @action closeFlyout() {
        this.flyout = this.flyout?.back ?? null;
    }

    get createLabels() {
        const label = (what) => (kindsFor(what, (permission) => this.abilities.can(permission)).length ? what : null);
        return { customer: label('customer'), facilitator: label('facilitator'), place: label('place') };
    }

    /**
     * Makes a customer, a facilitator or a place beside the order. `use(record)` gives the
     * saved one to the input it was asked from.
     */
    @action startCreate({ what, use, saveLabel = null }, term = '') {
        const [{ key, model }] = kindsFor(what, (permission) => this.abilities.can(permission));
        const record = this.store.createRecord(model, draftAttributes(what, key, term));
        const back = this.flyout?.kind === 'create' ? this.flyout.back : this.flyout;
        this.flyout = { kind: 'create', what, back, use, request: { what, kind: key, record, saveLabel } };
    }

    /** From the window's menu. Whether it opened: an order type's own form has no room for it. */
    startCreateFor(what) {
        if (this.profile || !this.createLabels[what]) {
            return false;
        }
        const use = {
            customer: (record) => setOrderCustomer(this.order, record),
            facilitator: (record) => {
                this.order.setProperties({ facilitator: record, driver: null });
                this.orderCreation.requestServiceQuoteRefresh('details.facilitator.changed', this.order);
            },
            place: (record) => this.routeForm?.takePlace(record),
        }[what];
        this.startCreate({ what, use });
        return true;
    }

    @action useCreated(record) {
        const { use } = this.flyout;
        this.closeFlyout();
        use(record);
    }

    @action toggleSection(id) {
        this.section = this.section === id ? null : id;
    }

    @action goToRequired() {
        const id = this.required[0]?.section;
        if (!id) {
            return;
        }
        if (!ALWAYS_OPEN.includes(id)) {
            this.section = id;
        }
        // eslint-disable-next-line ember/no-incorrect-calls-with-inline-anonymous-functions
        schedule('afterRender', () => document.getElementById(`new-order-${id}`)?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
    }

    @action toggleDispatch(isOn) {
        this.order.dispatched = isOn;
    }

    @action create() {
        this.args.onCreate?.(this.order);
    }
}
