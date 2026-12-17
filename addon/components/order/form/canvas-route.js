import OrderFormRouteComponent from './route';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { format, isValid } from 'date-fns';

function clock(value) {
    const date = value ? new Date(value) : null;
    return date && isValid(date) ? format(date, 'HH:mm') : null;
}

/**
 * W1 · Route and customers: each stop with its place, its customer and its time
 * window; drag to reorder, add a stop by searching. The route draws on the live
 * map as places are picked (the classic route section's preview).
 */
export default class OrderFormCanvasRouteComponent extends OrderFormRouteComponent {
    @service intl;
    @tracked openWindows = [];

    constructor() {
        super(...arguments);
        // A draft that already has stops (an import, a refresh) opens in multi-stop mode.
        if ((this.args.resource?.payload?.waypoints?.length ?? 0) > 0) {
            this.multipleWaypoints = true;
        }
    }

    get stopCards() {
        const waypoints = this.args.resource.payload?.waypoints ?? [];
        const entities = this.args.resource.payload?.entities ?? [];
        const stops = this.waypointRouteStops;

        return waypoints.map((waypoint, index) => {
            const placeId = waypoint.place?.id;
            const items = placeId ? entities.filter((entity) => entity.destination_uuid === placeId) : [];
            const start = clock(waypoint.time_window_start);
            const end = clock(waypoint.time_window_end);
            return {
                waypoint,
                index,
                number: index + 1,
                stop: stops[index],
                isPickup: waypoint.type === 'pickup',
                window: start || end ? `${start ?? '…'} – ${end ?? '…'}` : null,
                windowOpen: this.openWindows.includes(waypoint),
                itemsLine: items.length ? `${items.length} ${items.length === 1 ? 'item' : 'items'}` : null,
            };
        });
    }

    /** Single-drop mode: pickup, dropoff and return as stop rows. */
    get singleSlots() {
        const t = (key) => this.intl.t(key);
        return [
            { key: 'pickup', label: 'P', title: t('order.fields.pickup'), required: true, placeholder: t('order.fields.select-pickup') },
            { key: 'dropoff', label: 'D', title: t('order.fields.dropoff'), required: true, placeholder: t('order.fields.select-dropoff') },
            { key: 'return', label: 'R', title: t('order.fields.return'), required: false, placeholder: t('order.fields.select-return') },
        ];
    }

    get customerCount() {
        const ids = new Set((this.args.resource.payload?.waypoints ?? []).map((waypoint) => waypoint.customer?.id).filter(Boolean));
        return ids.size;
    }

    /** The route the map drew: its distance and drive time. */
    get routeSummary() {
        const summary = this.route?.summary ?? this.route?.routes?.[0]?.summary ?? null;
        const distance = Number(summary?.totalDistance);
        const seconds = Number(summary?.totalTime);
        // OSRM and Google report metres; Valhalla reports kilometres.
        const inKm = this.route?.engine === 'valhalla' || /kilomet/i.test(String(summary?.unit ?? ''));
        const km = inKm ? distance : distance / 1000;
        const parts = [];
        if (Number.isFinite(km) && km > 0) {
            parts.push(`${km.toFixed(1)} km`);
        }
        if (Number.isFinite(seconds) && seconds > 0) {
            parts.push(`${Math.round(seconds / 60)} min`);
        }
        return parts.join(' · ');
    }

    get nextStopNumber() {
        return (this.args.resource.payload?.waypoints?.length ?? 0) + 1;
    }

    @action setWaypointCustomer(waypoint, model) {
        waypoint.set('customer', model ?? null);
        waypoint.set('customer_type', model?.customer_type ? `fleet-ops:${model.customer_type}` : null);
    }

    @action setStopType(waypoint, type) {
        waypoint.set('type', type);
        this.requestServiceQuoteRefresh('route.waypoint.type.changed');
    }

    @action toggleWindow(waypoint) {
        this.openWindows = this.openWindows.includes(waypoint) ? this.openWindows.filter((open) => open !== waypoint) : [...this.openWindows, waypoint];
    }

    @action setStopWindow(waypoint, key, value) {
        waypoint.set(key, value);
    }

    /** The "Add stop" row: a new stop at the end, on the place searched for. */
    @action addStopAt(place) {
        if (!place) {
            return;
        }
        this.addWaypoint({});
        this.setWaypointPlace(this.args.resource.payload.waypoints.length - 1, place);
    }
}
