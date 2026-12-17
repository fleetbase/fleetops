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
            const windowStart = waypoint?.time_window_start ?? tracked?.time_window_start;
            const windowEnd = waypoint?.time_window_end ?? tracked?.time_window_end;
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

    /** A place's ETA: the order's ETA map gives seconds from now. */
    etaFor(place) {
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

    get doneKm() {
        return kilometres(this.tracker?.progress?.completed_distance_m);
    }

    get totalKm() {
        const done = Number(this.tracker?.progress?.completed_distance_m);
        const remaining = Number(this.tracker?.progress?.remaining_distance_m);
        if (Number.isFinite(done) && Number.isFinite(remaining)) {
            return kilometres(done + remaining);
        }
        return null;
    }

    get nextStop() {
        return this.stops.find((stop) => stop.isNext) ?? this.stops.find((stop) => !stop.completed) ?? null;
    }

    get watchStop() {
        return this.stops.find((stop) => stop.tight || (stop.spare !== null && stop.spare < 0)) ?? null;
    }

    get confidencePercent() {
        const score = this.tracker?.confidence_score ?? this.tracker?.confidence_percent ?? this.tracker?.confidence_percentage;
        if (score !== null && score !== undefined && Number.isFinite(Number(score))) {
            return Math.max(0, Math.min(100, Math.round(Number(score))));
        }
        return { high: 92, medium: 68, low: 34 }[this.tracker?.confidence] ?? null;
    }

    get confidenceTone() {
        return { high: 'ok', medium: 'warn', low: 'critical' }[this.tracker?.confidence] ?? 'neutral';
    }

    /** The header's facts after the status: next stop, delivered, distance done, confidence, the stop to watch. */
    get facts() {
        const facts = [];
        const next = this.nextStop;
        if (next && this.order?.started) {
            facts.push({ key: 'next', label: 'Next', value: [next.role === 'waypoint' ? `Stop ${next.label}` : next.name, next.time].filter(Boolean).join(' · '), tone: 'info' });
        }
        if (this.totalStopCount) {
            facts.push({ key: 'delivered', label: 'Delivered', value: `${this.completedStopCount} of ${this.totalStopCount}` });
        }
        if (this.doneKm !== null && this.totalKm !== null) {
            facts.push({ key: 'done', label: 'Done', value: `${this.doneKm} of ${this.totalKm} km` });
        } else if (this.remainingKm !== null) {
            facts.push({ key: 'remaining', label: 'To go', value: `${this.remainingKm} km` });
        }
        if (this.confidencePercent !== null) {
            facts.push({ key: 'confidence', label: 'Confidence', value: `${this.confidencePercent}%`, tone: this.confidenceTone });
        }
        if (this.watchStop) {
            facts.push({ key: 'watch', label: 'Watch', value: this.watchStop.role === 'waypoint' ? `stop ${this.watchStop.label}` : this.watchStop.name, tone: 'warn' });
        }
        return facts;
    }
}
