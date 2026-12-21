import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { schedule } from '@ember/runloop';
import isNotEmpty from '@fleetbase/ember-core/utils/is-not-empty';
import { itemTotals } from '../../utils/item-quantity';
import { draftStops } from '../../utils/stop-items';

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
    @tracked customFields;
    /** Beside the sheet: `{ kind: 'stop', stop }` or `{ kind: 'items' }`, one at a time. */
    @tracked flyout = null;
    /** The one section that is open. */
    @tracked section = null;
    /** Multiple stops, rather than a pickup and a drop-off. */
    @tracked isMultiple = this.waypoints.length > 0;
    routeForm = null;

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

    @action async useOrder(order) {
        try {
            await this.routeForm?.copyFrom(order);
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @action openStop(stop) {
        this.flyout = this.flyout?.kind === 'stop' && this.flyout.stop === stop ? null : { kind: 'stop', stop };
    }

    @action toggleItems() {
        this.flyout = this.isItemsOpen ? null : { kind: 'items' };
    }

    @action closeFlyout() {
        this.flyout = null;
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
