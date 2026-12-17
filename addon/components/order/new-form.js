import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import isNotEmpty from '@fleetbase/ember-core/utils/is-not-empty';

/**
 * `Order::NewForm` — the new order on the canvas (W1): one sheet beside the live
 * map with every section open, a section index at the top that says what is
 * done, what needs attention and what is optional, and a footer with the price,
 * what is left to fill in, and Create / Create & dispatch.
 *
 * Sections reuse the classic form's components (same data, same actions); they
 * only render the W1 way. An order type with an extension presentation profile
 * keeps the profile's own form layout.
 *
 * - `@resource`: the draft order
 * - `@controller`: the new order controller
 * - `@onCreate(order)`: create the order (Create & dispatch sets `dispatched` first)
 * - `@isCreating`
 */
export default class OrderNewFormComponent extends Component {
    @service orderPresentation;
    @service orderValidation;
    @service orderCreation;
    @service store;
    @tracked customFields;

    get order() {
        return this.args.resource;
    }

    get profile() {
        return this.orderPresentation.profileFor(this.order);
    }

    get hiddenFields() {
        return this.orderPresentation.hiddenFieldsFor(this.order);
    }

    get payload() {
        return this.order?.payload;
    }

    get waypoints() {
        return this.payload?.waypoints ?? [];
    }

    // -------------------------------------------------------------------------
    // Section state
    // -------------------------------------------------------------------------

    get hasOrderType() {
        return isNotEmpty(this.order?.order_config_uuid) && isNotEmpty(this.order?.type);
    }

    get hasRoute() {
        if (this.waypoints.length) {
            return this.waypoints.length >= 2 && this.waypoints.every((waypoint) => waypoint.place);
        }
        return isNotEmpty(this.payload?.pickup) && isNotEmpty(this.payload?.dropoff);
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

    get hasCustomFieldGroups() {
        return Boolean(this.order?.order_config) && (this.customFields?.customFieldGroups?.length ?? 0) > 0;
    }

    get entities() {
        return this.payload?.entities ?? [];
    }

    get selectedQuote() {
        const override = this.orderCreation.getServiceQuoteOverride?.(this.order);
        if (override?.mode === 'locked' && override.quote) {
            return override.quote;
        }
        const uuid = this.order?.service_quote_uuid;
        if (!uuid) {
            return null;
        }
        return this.store.peekAll('service-quote').find((quote) => quote.uuid === uuid || quote.id === uuid) ?? null;
    }

    /**
     * The section index (W1): ok when done, attention when something required
     * is missing, optional otherwise. `anchor` is the section's element id.
     */
    get sections() {
        const order = this.order;
        const cfMissing = this.missingCustomFields.length > 0;
        const list = [
            { id: 'order', label: 'Order', state: this.hasOrderType ? 'ok' : 'attention' },
            { id: 'route', label: 'Route', state: this.hasRoute ? 'ok' : 'attention' },
            { id: 'payload', label: 'Payload', state: this.entities.length ? 'ok' : 'optional' },
            this.hasCustomFieldGroups ? { id: 'fields', label: 'Fields', state: cfMissing ? 'attention' : 'ok' } : null,
            { id: 'driver', label: 'Driver', state: order?.driver_assigned || order?.adhoc ? 'ok' : 'optional' },
            { id: 'price', label: 'Price', state: this.selectedQuote ? 'ok' : 'optional' },
            { id: 'notes', label: 'Notes', state: order?.notes || order?.files?.length ? 'ok' : 'optional' },
            { id: 'proof', label: 'Proof', state: order?.pod_required ? (order.pod_method ? 'ok' : 'attention') : 'optional' },
        ].filter(Boolean);

        return list.map((section, index) => ({ ...section, number: index + 1, anchor: `new-order-${section.id}` }));
    }

    get sectionsById() {
        return Object.fromEntries(this.sections.map((section) => [section.id, section]));
    }

    // -------------------------------------------------------------------------
    // Footer
    // -------------------------------------------------------------------------

    /** What still has to be filled in before the order can be created, each pointing at its section. */
    get required() {
        const items = [];
        if (!this.hasOrderType) {
            items.push({ key: 'type', label: 'Order type', section: 'order' });
        }
        if (!this.hasRoute) {
            items.push({ key: 'route', label: this.waypoints.length ? 'A place for every stop' : 'Pickup and dropoff', section: 'route' });
        }
        for (const label of this.missingCustomFields) {
            items.push({ key: `cf-${label}`, label, section: 'fields' });
        }
        if (this.order?.pod_required && !this.order?.pod_method) {
            items.push({ key: 'pod', label: 'Proof method', section: 'proof' });
        }
        return items;
    }

    get firstRequiredSection() {
        return this.required[0]?.section ?? 'order';
    }

    get requiredLine() {
        const items = this.required;
        if (!items.length) {
            return null;
        }
        return `${items.length} required: ${items.map((item) => item.label).join(', ')}`;
    }

    get warnings() {
        const warnings = [];
        for (const [index, waypoint] of this.waypoints.entries()) {
            if (waypoint.place?.hasInvalidCoordinates) {
                warnings.push({ key: `coords-${index}`, label: `stop ${index + 1} has no valid coordinates`, section: 'route' });
            }
        }
        for (const key of ['pickup', 'dropoff', 'return']) {
            if (this.payload?.[key]?.hasInvalidCoordinates) {
                warnings.push({ key: `coords-${key}`, label: `the ${key} has no valid coordinates`, section: 'route' });
            }
        }
        return warnings;
    }

    get warningLine() {
        const items = this.warnings;
        if (!items.length) {
            return null;
        }
        return `${items.length} ${items.length === 1 ? 'warning' : 'warnings'}: ${items.map((item) => item.label).join(', ')}`;
    }

    get canCreate() {
        return this.orderValidation.validate(this.order, this.customFields) && !this.args.isCreating;
    }

    get stopCount() {
        if (this.waypoints.length) {
            return this.waypoints.length;
        }
        return ['pickup', 'dropoff', 'return'].filter((key) => this.payload?.[key]).length;
    }

    get priceLine() {
        const quote = this.selectedQuote;
        const parts = [];
        if (quote?.public_id) {
            parts.push(quote.public_id);
        }
        if (this.stopCount) {
            parts.push(`${this.stopCount} ${this.stopCount === 1 ? 'stop' : 'stops'}`);
        }
        return parts.join(' · ');
    }

    get dispatchLine() {
        const driver = this.order?.driver_assigned;
        if (this.order?.adhoc) {
            return 'Offered to nearby drivers';
        }
        return driver ? `To ${driver.name}` : 'No driver yet: it waits in Dispatch';
    }

    // -------------------------------------------------------------------------
    // Actions
    // -------------------------------------------------------------------------

    @action setCustomFields(manager) {
        this.customFields = manager;
    }

    @action jumpTo(sectionId, event) {
        event?.preventDefault?.();
        const section = this.sectionsById[sectionId];
        const element = section ? document.getElementById(section.anchor) : null;
        element?.scrollIntoView?.({ behavior: 'smooth', block: 'start' });
    }

    @action create(dispatch = false) {
        if (dispatch) {
            this.order.dispatched = true;
        }
        if (typeof this.args.onCreate === 'function') {
            this.args.onCreate(this.order);
        }
    }

    @action toggleDispatch(toggled) {
        this.order.dispatched = toggled;
    }
}
