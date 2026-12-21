import { isArray } from '@ember/array';
import { format, isValid } from 'date-fns';
import { buildServiceStopsFromPayload, describeRoutePoint } from './route-visualization';
import { colorForId } from './route-colors';

/** A stop's window may still be met when it closes this many minutes or more after its ETA. */
const TIGHT_WINDOW_MINUTES = 15;

const COMPLETED_STATUSES = ['completed', 'delivered', 'picked_up', 'pickup_completed', 'dropoff_completed'];

export function toDate(value) {
    if (!value) {
        return null;
    }
    const date = value instanceof Date ? value : new Date(value);
    return isValid(date) ? date : null;
}

export function clock(value) {
    const date = toDate(value);
    return date ? format(date, 'HH:mm') : null;
}

export function humanize(value) {
    const text = String(value ?? '')
        .replace(/[_-]+/g, ' ')
        .trim();
    return text ? text.charAt(0).toUpperCase() + text.slice(1) : '';
}

export function initials(name) {
    return String(name ?? '')
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part.charAt(0).toUpperCase())
        .join('');
}

export function kilometres(metres) {
    const value = Number(metres);
    if (!Number.isFinite(value)) {
        return null;
    }
    return `${(value / 1000).toFixed(1)}`;
}

/**
 * An order as a dispatcher reads it (X4): its stops with their windows, times and
 * states, how far it has come, and the facts the header leads with. Shared by the
 * order dock and its header so both say the same.
 */
export class OrderDispatch {
    constructor(order) {
        this.order = order;
    }

    get tracker() {
        return this.order?.tracker_data ?? null;
    }

    get routeColor() {
        return colorForId(this.order?.public_id ?? this.order?.id ?? 'order-route');
    }

    /** The tracker's stop for a place, matched by uuid or public id. */
    trackerStopFor(place) {
        const stops = isArray(this.tracker?.stops) ? this.tracker.stops : [];
        return stops.find((stop) => (place?.id && stop.uuid === place.id) || (place?.public_id && stop.public_id === place.public_id)) ?? null;
    }

    get nextStopKey() {
        const next = this.tracker?.active_stop ?? this.tracker?.next_stop ?? null;
        return next?.uuid ?? next?.public_id ?? null;
    }

    get stops() {
        const payload = this.order?.payload;
        const waypoints = payload?.waypoints ?? [];

        return buildServiceStopsFromPayload(payload).map((point, index) => {
            const { label, markerColor } = describeRoutePoint(point, this.routeColor);
            const place = point.place;
            const waypoint = point.role === 'waypoint' ? (waypoints.objectAt?.(point.stopNumber - 1) ?? waypoints[point.stopNumber - 1]) : null;
            const tracked = this.trackerStopFor(place);
            const status = String(waypoint?.status_code ?? tracked?.status ?? '').toLowerCase();
            const completed = tracked?.completed === true || waypoint?.complete === true || COMPLETED_STATUSES.includes(status);
            // The order's own window is the dropoff's, as the server's tracking has it.
            const own = point.role === 'dropoff' ? this.order : null;
            const windowStart = waypoint?.time_window_start ?? tracked?.time_window_start ?? own?.time_window_start;
            const windowEnd = waypoint?.time_window_end ?? tracked?.time_window_end ?? own?.time_window_end;
            const eta = this.etaFor(place);
            const isNext = !completed && this.nextStopKey !== null && [place?.id, place?.public_id].includes(this.nextStopKey);
            const spare = eta && toDate(windowEnd) ? Math.round((toDate(windowEnd).getTime() - eta.getTime()) / 60000) : null;
            const tight = !completed && spare !== null && spare < TIGHT_WINDOW_MINUTES;
            const name = place?.name || waypoint?.customer?.name || place?.street1 || place?.address || '—';

            let state = { label: 'Pending', tone: 'neutral' };
            if (completed) {
                state = { label: point.role === 'pickup' ? 'Picked up' : 'Delivered', tone: 'ok' };
            } else if (spare !== null && spare < 0) {
                state = { label: 'Late', tone: 'critical' };
            } else if (tight) {
                state = { label: 'Tight', tone: 'warn' };
            } else if (isNext) {
                state = { label: 'Next', tone: 'info' };
            }

            return {
                key: place?.id ?? `${point.role}-${index}`,
                role: point.role,
                label,
                markerColor,
                name,
                place,
                waypoint,
                customer: waypoint?.customer ?? null,
                trackingNumberUuid: tracked?.tracking_number_uuid ?? point.trackingNumberUuid ?? null,
                serviceSeconds: Number(waypoint?.service_time ?? tracked?.service_time) || null,
                windowEnd: toDate(windowEnd),
                doneAt: completed ? toDate(tracked?.status_at) : null,
                window: windowStart || windowEnd ? `${clock(windowStart) ?? '…'}–${clock(windowEnd) ?? '…'}` : null,
                time: completed ? null : clock(eta),
                eta,
                spare,
                completed,
                isNext,
                tight,
                state,
            };
        });
    }

    /**
     * A place's ETA: the tracker's, which stays the same time as the minutes pass, else the order's
     * ETA map, in seconds from now. None while the server says there is no live estimate.
     */
    etaFor(place) {
        const legs = isArray(this.tracker?.route?.legs) ? this.tracker.route.legs : [];
        const leg = legs.find(({ stop }) => stop && ((place?.id && stop.uuid === place.id) || (place?.public_id && stop.public_id === place.public_id)));
        if (leg?.eta_at) {
            return toDate(leg.eta_at);
        }
        if (this.tracker?.lifecycle?.show_live_eta === false) {
            return null;
        }
        const seconds = Number(this.order?.eta?.[place?.id]);
        return Number.isFinite(seconds) && seconds >= 0 ? new Date(Date.now() + seconds * 1000) : null;
    }

    get completedStopCount() {
        return this.tracker?.progress?.completed_stops ?? this.stops.filter((stop) => stop.completed).length;
    }

    get totalStopCount() {
        return this.tracker?.progress?.total_stops ?? this.stops.length;
    }

    get remainingKm() {
        return kilometres(this.tracker?.progress?.remaining_distance_m ?? this.tracker?.route?.distance_m);
    }

    get nextStop() {
        return this.stops.find((stop) => stop.isNext) ?? this.stops.find((stop) => !stop.completed) ?? null;
    }

    get confidencePercent() {
        const score = this.tracker?.confidence_score ?? this.tracker?.confidence_percent ?? this.tracker?.confidence_percentage;
        if (score !== null && score !== undefined && Number.isFinite(Number(score))) {
            return Math.max(0, Math.min(100, Math.round(Number(score))));
        }
        return { high: 92, medium: 68, low: 34 }[this.tracker?.confidence] ?? null;
    }

    /** The tracker's confidence in a word: high, medium or low (from the score when there is no word). */
    get confidenceWord() {
        const word = this.tracker?.confidence;
        if (['high', 'medium', 'low'].includes(word)) {
            return word;
        }
        const percent = this.confidencePercent;
        if (percent === null) {
            return null;
        }
        return percent >= 80 ? 'high' : percent >= 50 ? 'medium' : 'low';
    }
}
