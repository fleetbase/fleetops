import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { isArray } from '@ember/array';
import { task } from 'ember-concurrency';
import { format } from 'date-fns';
import { OrderDispatch, clock, humanize, initials } from '../../utils/order-dispatch';
import { orderChanges } from '../../controllers/operations/orders/index/details/activity';
import { trackingPath } from '../tracking-page';

/**
 * `Order::DispatchView` — the order on the canvas as a dispatcher works it (X4):
 * a dock along the bottom of the map with the stops, the payload, the activity
 * and the details side by side, and, top right, what needs attention, the
 * order's actions and the people to call.
 *
 * The map above shows only this order (its route, stops and live driver): the
 * details route asks the backdrop for that while the dock is open.
 */
export default class OrderDispatchViewComponent extends Component {
    @service orderActions;
    @service fetch;
    @service notifications;
    @service abilities;
    @service hostRouter;
    @service('universe/menu-service') menuService;
    @tracked proofs = [];

    constructor() {
        super(...arguments);
        this.loadTracker.perform();
        this.loadProofs.perform();
    }

    get order() {
        return this.args.resource;
    }

    get tracker() {
        return this.order?.tracker_data ?? null;
    }

    /** Rebuilt when the order's tracker or payload changes (the getters below read through it). */
    get dispatch() {
        return new OrderDispatch(this.order);
    }

    get stops() {
        return this.dispatch.stops;
    }

    get completedStopCount() {
        return this.dispatch.completedStopCount;
    }

    get totalStopCount() {
        return this.dispatch.totalStopCount;
    }

    get remainingKm() {
        return this.dispatch.remainingKm;
    }

    get watchStop() {
        return this.dispatch.watchStop;
    }

    get isClosed() {
        return this.args.isClosed === true;
    }

    // -------------------------------------------------------------------------
    // Stops
    // -------------------------------------------------------------------------

    get stopsSummary() {
        const parts = [`${this.completedStopCount} of ${this.totalStopCount}`];
        if (this.remainingKm !== null) {
            parts.push(`${this.remainingKm} km to go`);
        }
        return parts.join(' · ');
    }

    // -------------------------------------------------------------------------
    // Payload
    // -------------------------------------------------------------------------

    get items() {
        const entities = this.order?.payload?.entities ?? [];
        const stops = this.stops;

        return entities.map((entity) => {
            const stop = stops.find((candidate) => candidate.place?.id && candidate.place.id === entity.destination_uuid) ?? null;
            const weight = Number(entity.weight);
            let state = this.order?.started ? 'On board' : 'Waiting';
            if (stop?.completed && stop.role !== 'pickup') {
                state = 'Delivered';
            } else if (String(this.order?.status).toLowerCase() === 'completed') {
                state = 'Delivered';
            }

            return {
                key: entity.id ?? entity.public_id ?? entity.name,
                entity,
                name: entity.name || humanize(entity.type) || 'Item',
                stop: stop ? stop.label : '—',
                qty: Number(entity.meta?.quantity) || 1,
                weight: Number.isFinite(weight) && weight > 0 ? weight.toFixed(1) : '—',
                weightUnit: entity.weight_unit,
                state,
                delivered: state === 'Delivered',
            };
        });
    }

    get payloadSummary() {
        const items = this.items;
        const kg = items.reduce((sum, item) => sum + (Number(item.weight) || 0), 0);
        const parts = [`${items.length} ${items.length === 1 ? 'item' : 'items'}`];
        if (kg > 0) {
            parts.push(`${kg.toFixed(1)} kg`);
        }
        return parts.join(' · ');
    }

    // -------------------------------------------------------------------------
    // Activity
    // -------------------------------------------------------------------------

    get changes() {
        return orderChanges(this.order);
    }

    // -------------------------------------------------------------------------
    // Details
    // -------------------------------------------------------------------------

    get details() {
        const order = this.order;
        const rows = [
            { key: 'customer', label: 'Ships for', value: order?.customer?.name ?? order?.customer_name },
            { key: 'facilitator', label: 'Facilitator', value: order?.facilitator?.name ?? order?.facilitator_name },
            { key: 'service', label: 'Service', value: this.serviceLine },
            { key: 'scheduled', label: 'Scheduled', value: order?.scheduledAt ?? (order?.scheduled_at ? format(order.scheduled_at, 'd MMM HH:mm') : null) },
            { key: 'vehicle', label: 'Vehicle', value: order?.vehicle_assigned?.displayName ?? order?.vehicle_assigned?.plate_number },
            { key: 'type', label: 'Type', value: humanize(order?.type) },
            { key: 'internal-id', label: 'Internal ID', value: order?.internal_id },
            { key: 'pod', label: 'Proof', value: order?.pod_required ? humanize(order?.pod_method) || 'Required' : null },
        ];

        for (const value of order?.custom_field_values ?? []) {
            const label = value.custom_field?.label ?? value.custom_field?.name;
            if (label) {
                rows.push({ key: `cf-${value.id}`, label, value: value.value });
            }
        }

        return rows.filter((row) => row.value !== null && row.value !== undefined && row.value !== '');
    }

    get serviceLine() {
        const rate = this.order?.purchase_rate;
        const quote = rate?.service_quote;
        if (!quote) {
            return null;
        }
        const amount = quote.amount ?? rate?.amount;
        const currency = quote.currency ?? this.order?.currency;
        const money = amount !== null && amount !== undefined ? `${currency ?? ''} ${(Number(amount) / 100).toFixed(2)}`.trim() : null;
        return [money, quote.service_rate_name].filter(Boolean).join(' · ');
    }

    get metadataCount() {
        const meta = this.order?.meta;
        return meta && typeof meta === 'object' ? Object.keys(meta).length : 0;
    }

    // -------------------------------------------------------------------------
    // Attention, actions and people
    // -------------------------------------------------------------------------

    /** What the dispatcher should look at first, with the action that answers it. */
    get alert() {
        if (this.isClosed) {
            return null;
        }
        if (!this.order?.has_driver_assigned && !this.order?.driver_assigned) {
            return { tone: 'warn', title: 'No driver assigned', body: 'The order is waiting for a driver.', action: { label: 'Assign driver', icon: 'user-plus', fn: this.reassign } };
        }
        const watch = this.watchStop;
        if (watch) {
            const late = watch.spare < 0;
            const what = watch.role === 'waypoint' ? `Stop ${watch.label}` : watch.name;
            return {
                tone: late ? 'critical' : 'warn',
                title: late ? `${what} will miss its window` : `${what} is tight on its window`,
                body: [`ETA ${watch.time}`, watch.window ? `window ${watch.window}` : null, late ? `${Math.abs(watch.spare)} min late` : `${watch.spare} min spare`]
                    .filter(Boolean)
                    .join(' · '),
                action: this.canEditRoute ? { label: 'Reorder stops', icon: 'arrow-down-up-across-line', fn: this.editRoute } : null,
            };
        }
        const warnings = isArray(this.tracker?.warnings) ? this.tracker.warnings : [];
        if (warnings.includes('stale_driver_location') && this.order?.started) {
            return {
                tone: 'warn',
                title: 'Driver location is stale',
                body: 'The app has not reported a position recently.',
                action: { label: 'Ping app', icon: 'bell', fn: () => this.pingDriver.perform() },
            };
        }
        return null;
    }

    get canUpdate() {
        return this.abilities.can('fleet-ops update order');
    }

    get canEditRoute() {
        return this.canUpdate && !this.isClosed;
    }

    get opsActions() {
        const can = (permission) => !permission || this.abilities.can(permission);
        const open = !this.isClosed;
        const driverAssigned = Boolean(this.order?.has_driver_assigned || this.order?.driver_assigned);

        return [
            { id: 'update-activity', label: 'Update activity', icon: 'signal', show: open && can('fleet-ops update order'), fn: this.updateActivity },
            { id: 'reassign', label: driverAssigned ? 'Reassign' : 'Assign driver', icon: 'user-pen', show: open && can('fleet-ops assign-driver-for order'), fn: this.reassign },
            { id: 'ping', label: 'Ping app', icon: 'bell', show: open && driverAssigned, fn: () => this.pingDriver.perform(), busy: this.pingDriver.isRunning },
            { id: 'edit-details', label: 'Reschedule', icon: 'calendar', show: open && can('fleet-ops update order'), fn: this.editDetails },
            { id: 'edit-route', label: 'Edit route', icon: 'pencil', show: this.canEditRoute, fn: this.editRoute },
            { id: 'optimize', label: 'Optimize', icon: 'wand-magic-sparkles', show: open && can('fleet-ops optimize order') && this.stops.length > 2, fn: this.optimize },
            { id: 'label', label: 'Label', icon: 'print', show: can('fleet-ops view order'), fn: this.viewLabel },
            { id: 'tracking-link', label: 'Tracking link', icon: 'link', show: Boolean(this.order?.tracking), fn: this.copyTrackingLink, accent: true },
            { id: 'socket', label: 'Socket', icon: 'headphones', show: true, fn: this.listenToSocket },
            { id: 'metadata', label: 'Metadata', icon: 'table', show: true, fn: this.viewMetadata },
            { id: 'cancel', label: 'Cancel order', icon: 'ban', show: open && can('fleet-ops cancel order'), fn: this.cancel, danger: true },
        ].filter((item) => item.show);
    }

    get people() {
        const people = [];
        const driver = this.order?.driver_assigned;
        if (driver) {
            const age = Number(this.tracker?.driver?.location_age_seconds);
            const live = this.tracker?.driver?.online === true || driver.online === true;
            const ageLabel = Number.isFinite(age) ? (age < 60 ? `${Math.round(age)} s` : age < 3600 ? `${Math.round(age / 60)} min` : null) : null;
            people.push({
                key: 'driver',
                name: driver.name,
                role: 'driver',
                initials: initials(driver.name),
                photoUrl: driver.photo_url,
                line: [driver.vehicle_name ?? this.order?.vehicle_assigned?.plate_number, live ? `live${ageLabel ? ` ${ageLabel}` : ''}` : 'offline', driver.phone]
                    .filter(Boolean)
                    .join(' · '),
                phone: driver.phone,
                tone: 'accent',
            });
        }

        const seen = new Set();
        for (const stop of this.stops) {
            const customer = stop.customer;
            if (!customer || seen.has(customer.id)) {
                continue;
            }
            seen.add(customer.id);
            people.push({
                key: `customer-${customer.id}`,
                name: customer.name,
                role: stop.role === 'waypoint' ? `stop ${stop.label}` : stop.role,
                initials: initials(customer.name),
                photoUrl: customer.photo_url,
                line: customer.phone,
                phone: customer.phone,
                tone: 'violet',
            });
        }

        const customer = this.order?.customer;
        if (customer && !seen.has(customer.id)) {
            people.push({
                key: 'customer',
                name: customer.name,
                role: 'customer',
                initials: initials(customer.name),
                photoUrl: customer.photo_url,
                line: customer.phone,
                phone: customer.phone,
                tone: 'amber',
            });
        }

        return people;
    }

    get latestProof() {
        return this.proofs[0] ?? null;
    }

    get latestProofLine() {
        const proof = this.latestProof;
        if (!proof) {
            return null;
        }
        return [proof.remarks, clock(proof.created_at)].filter(Boolean).join(' · ');
    }

    /** Extension tabs (Invoice and the like) for the order, shown as links on the canvas. */
    get extensionTabs() {
        const tabs = this.menuService.getMenuItems('fleet-ops:component:order:details');
        return isArray(tabs) ? tabs : [];
    }

    // -------------------------------------------------------------------------
    // Loading
    // -------------------------------------------------------------------------

    @task *loadTracker() {
        if (!this.order?.id || typeof this.order.loadTrackerData !== 'function') {
            return;
        }
        try {
            yield this.order.loadTrackerData();
            if (typeof this.order.loadETA === 'function') {
                yield this.order.loadETA();
            }
        } catch {
            // Tracking is optional: the dock shows what the order itself knows.
        }
    }

    @task *loadProofs() {
        if (!this.order?.id) {
            return;
        }
        try {
            const proofs = yield this.fetch.get(`orders/${this.order.id}/proofs`);
            this.proofs = (isArray(proofs) ? proofs : []).slice().sort((a, b) => new Date(b.created_at ?? 0).getTime() - new Date(a.created_at ?? 0).getTime());
        } catch {
            this.proofs = [];
        }
    }

    @task *pingDriver() {
        try {
            yield this.fetch.post(`orders/${this.order.id}/ping-driver`);
            this.notifications.success('Driver app ping sent.');
        } catch (error) {
            this.notifications.error(error?.message ?? 'Unable to ping the driver app.');
        }
    }

    // -------------------------------------------------------------------------
    // Actions
    // -------------------------------------------------------------------------

    @action run(item) {
        item?.fn?.();
    }

    @action updateActivity() {
        this.orderActions.updateActivity(this.order, { onFinish: this.args.onActivityChanged });
    }

    @action reassign() {
        this.orderActions.assignDriver(this.order);
    }

    @action editDetails() {
        this.orderActions.editOrderDetails(this.order);
    }

    @action editRoute() {
        this.orderActions.editRoute(this.order);
    }

    @action optimize() {
        this.orderActions.optimizeOrderRoutes([this.order]);
    }

    @action viewLabel() {
        this.orderActions.viewLabel(this.order);
    }

    @action viewMetadata() {
        this.orderActions.viewMetadata(this.order);
    }

    @action cancel() {
        this.orderActions.cancel(this.order);
    }

    @action listenToSocket() {
        this.hostRouter.transitionTo('console.developers.sockets.view', `order.${this.order.public_id}`);
    }

    @action async copyTrackingLink() {
        const url = `${window.location.origin}${trackingPath(null, this.order.tracking)}`;
        try {
            await navigator.clipboard.writeText(url);
            this.notifications.success('Tracking link copied.');
        } catch {
            this.notifications.info(url);
        }
    }
}
