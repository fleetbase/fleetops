import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action, get } from '@ember/object';
import { isArray } from '@ember/array';
import { task } from 'ember-concurrency';
import { format } from 'date-fns';
import { OrderDispatch, humanize } from '../../utils/order-dispatch';

const weightOf = (entity) => {
    const weight = Number(entity?.weight);
    return Number.isFinite(weight) && weight > 0 ? weight : 0;
};

const quantityOf = (entity) => Number(entity?.meta?.quantity) || 1;

const itemName = (entity) => {
    const name = entity?.name || humanize(entity?.type) || 'Item';
    const quantity = quantityOf(entity);
    return quantity > 1 ? `${quantity} × ${name}` : name;
};

/**
 * Whether the order moved on since its window last loaded. It opens before its history is there,
 * and the history arriving is no news: it is what the server already answered from.
 *
 * @param {{ id: String, status: String, history: Number }} seen
 * @param {{ id: String, status: String, history: Number }} now
 */
export function isNewActivity(seen, now) {
    return seen.id !== now.id || seen.status !== now.status || (seen.history !== now.history && seen.history > 0);
}

/**
 * `Order::StoryView` — an order on the canvas (X3): how far the route has come
 * along the top, then two panes, the story (what happened and what is next,
 * with the comments) and the facts (stops and payload, people, the service
 * rate, custom fields, extension details and documents).
 *
 * The map beside it shows only this order: the details route asks the backdrop
 * for that while the window is open.
 */
export default class OrderStoryViewComponent extends Component {
    @service fetch;
    @service('universe/menu-service') menuService;
    @service orderChats;
    @tracked proofs = [];
    @tracked nextActivity = null;

    /** What was on screen when it last loaded. */
    #loadedFor = {};

    constructor() {
        super(...arguments);
        this.load();
    }

    /** Again when the order's status or history changes (an activity update): neither is set by these loads. */
    @action loadChanges() {
        const now = this.#now();
        if (isNewActivity(this.#loadedFor, now)) {
            this.load();
        } else {
            this.#loadedFor = now;
        }
    }

    #now() {
        return { id: this.order?.id, status: this.order?.status, history: this.order?.tracking_statuses?.length ?? 0 };
    }

    @action load() {
        this.#loadedFor = this.#now();
        this.loadTracker.perform();
        this.loadProofs.perform();
        this.loadNextActivity.perform();
    }

    get order() {
        return this.args.resource;
    }

    /** Its messages, beside the story while they are open; the header's Messages button opens them. */
    get chat() {
        return this.orderChats.of(this.order);
    }

    get isClosed() {
        return this.args.isClosed === true;
    }

    /** Rebuilt when the order's tracker or payload changes (the getters below read through it). */
    get dispatch() {
        return new OrderDispatch(this.order);
    }

    get stops() {
        return this.dispatch.stops;
    }

    get entities() {
        return this.order?.payload?.entities ?? [];
    }

    // -------------------------------------------------------------------------
    // Route progress
    // -------------------------------------------------------------------------

    /** Each stop on the progress line: its marker, name and what it says now. */
    get progress() {
        const stops = this.stops;
        const lastDone = stops.reduce((last, stop, index) => (stop.completed ? index : last), -1);

        return stops.map((stop, index) => {
            let line = stop.state.label;
            let tone = stop.state.tone;
            if (!stop.completed) {
                if (stop.time) {
                    // On time, tight or late is against the stop's window: with none, only the ETA.
                    const how = stop.spare === null ? null : ({ critical: 'late', warn: 'tight' }[stop.state.tone] ?? 'on time');
                    line = [`ETA ${stop.time}`, how].filter(Boolean).join(' · ');
                    tone = how ? ({ late: 'critical', tight: 'warn' }[how] ?? 'ok') : 'muted';
                } else if (stop.window) {
                    line = stop.window;
                    tone = 'muted';
                } else {
                    tone = 'muted';
                }
            }

            return {
                ...stop,
                line,
                lineTone: tone,
                doneBefore: index <= lastDone,
                // Half way to the next stop: as far as the driver's puck.
                doneAfter: index <= lastDone,
            };
        });
    }

    /** Where the driver sits on the progress line: between the last stop done and the next. */
    get driverMarkerStyle() {
        const stops = this.stops;
        if (!this.order?.started || !this.order?.driver_assigned || stops.length < 2 || this.isClosed) {
            return null;
        }
        const lastDone = stops.reduce((last, stop, index) => (stop.completed ? index : last), -1);
        // Before the first stop is done there is no line behind the driver to sit on.
        if (lastDone < 0 || lastDone >= stops.length - 1) {
            return null;
        }
        const left = ((lastDone + 1) / stops.length) * 100;
        return `left: ${left}%`;
    }

    get driverMarkerLabel() {
        const next = this.dispatch.nextStop;
        const km = this.dispatch.remainingKm;
        return ['Driver', km !== null ? `${km} km to go` : null, next ? `next ${next.name}` : null].filter(Boolean).join(', ');
    }

    // -------------------------------------------------------------------------
    // Story
    // -------------------------------------------------------------------------

    /** What comes next and what is happening now, above the history. */
    get lead() {
        if (this.isClosed) {
            return [];
        }
        const items = [];
        const next = this.dispatch.nextStop;
        if (this.nextActivity) {
            items.push({
                key: 'next',
                kind: 'next',
                title: this.nextActivity.status ?? humanize(this.nextActivity.code),
                time: 'Up next',
                detail: this.order?.order_config?.name ? `Activity flow: ${this.order.order_config.name}` : this.nextActivity.details,
            });
        }
        if (this.order?.started && next) {
            const km = this.dispatch.remainingKm;
            const confidence = this.dispatch.confidencePercent;
            items.push({
                key: 'now',
                kind: 'now',
                title: next.role === 'waypoint' ? `En route to stop ${next.label}` : `En route to ${next.role}`,
                time: 'Now',
                detail: [km !== null ? `${km} km` : null, next.time ? `ETA ${next.time}` : null, confidence !== null ? `${this.dispatch.confidenceWord} confidence` : null]
                    .filter(Boolean)
                    .join(' · '),
            });
        }
        return items;
    }

    // -------------------------------------------------------------------------
    // Facts
    // -------------------------------------------------------------------------

    get payloadSummary() {
        const entities = this.entities;
        const kg = entities.reduce((sum, entity) => sum + weightOf(entity), 0);
        const parts = [`${entities.length} ${entities.length === 1 ? 'item' : 'items'}`];
        if (kg > 0) {
            parts.push(`${kg.toFixed(1)} kg`);
        }
        return parts.join(' · ');
    }

    /** The stops with what is delivered at each, its stop tracking number and window. */
    get stopRows() {
        const entities = this.entities;
        return this.stops.map((stop) => {
            const placeId = stop.place?.id;
            const dropped = placeId ? entities.filter((entity) => entity.destination_uuid === placeId) : [];
            let items = dropped.map(itemName).join(' · ');
            if (!items && stop.role === 'pickup' && entities.length) {
                items = `${entities.length} ${entities.length === 1 ? 'item' : 'items'} ${stop.completed ? 'collected' : 'to collect'}`;
            }
            const area = stop.place?.neighborhood || stop.place?.district || stop.place?.city || null;
            const code = [stop.waypoint?.tracking, stop.window].filter(Boolean).join(' · ');

            return { ...stop, area: area !== stop.name ? area : null, items, code };
        });
    }

    get people() {
        const order = this.order;
        const vehicle = order?.vehicle_assigned;
        const rows = [
            { key: 'driver', label: 'Driver', value: order?.driver_assigned?.name ?? order?.driver_name },
            { key: 'vehicle', label: 'Vehicle', value: vehicle?.displayName ?? vehicle?.display_name ?? vehicle?.plate_number },
            { key: 'customer', label: 'Ships for', value: order?.customer?.name ?? order?.customer_name },
            { key: 'facilitator', label: 'Facilitator', value: order?.facilitator?.name ?? order?.facilitator_name },
            { key: 'scheduled', label: 'Scheduled', value: order?.scheduled_at ? format(order.scheduled_at, 'd MMM, HH:mm') : null },
            { key: 'internal-id', label: 'Internal ID', value: order?.internal_id },
            { key: 'pod', label: 'Proof', value: order?.pod_required ? humanize(order?.pod_method) || 'Required' : null },
        ];
        return rows.filter((row, index) => index < 4 || (row.value !== null && row.value !== undefined && row.value !== ''));
    }

    /** The quote itself: `service_quote` is an async relation, so a proxy that throws on a plain read. */
    get quote() {
        return get(this.order ?? {}, 'purchase_rate.service_quote.content') ?? null;
    }

    get quoteLine() {
        const quote = this.quote;
        return quote ? [quote.service_rate_name, quote.public_id].filter(Boolean).join(' · ') : null;
    }

    /** Extension pages for the order (Invoice and the like). */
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
            // Tracking is optional: the window shows what the order itself knows.
        }
    }

    @task *loadProofs() {
        if (!this.order?.id) {
            return;
        }
        try {
            const proofs = yield this.fetch.get(`orders/${this.order.id}/proofs`);
            this.proofs = isArray(proofs) ? proofs : [];
        } catch {
            this.proofs = [];
        }
    }

    /** The activity the order's flow offers next (read only: nothing is changed). */
    @task *loadNextActivity() {
        if (!this.order?.id || this.isClosed) {
            return;
        }
        try {
            const activities = yield this.fetch.get(`orders/next-activity/${this.order.id}`);
            this.nextActivity = isArray(activities) && activities.length ? activities[0] : null;
        } catch {
            this.nextActivity = null;
        }
    }
}
