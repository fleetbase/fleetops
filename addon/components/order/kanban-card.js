import Component from '@glimmer/component';
import { inject as service } from '@ember/service';

/** A place's short label: its name, else its street address. */
function placeLabel(place) {
    return place?.name || place?.street1 || place?.address || '—';
}

/** Statuses whose tile is edged in red as needing action (J1: Exceptions). */
export const ALERT_STATUSES = ['failed', 'attempt_failed', 'canceled'];

function clock(value) {
    const date = value instanceof Date ? value : new Date(value);
    return Number.isNaN(date.getTime()) ? null : date.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
}

/**
 * `Order::KanbanCard` — one order on the order board. The classic layout keeps
 * the full card (progress, pickup and dropoff, customer and driver); the canvas
 * layout shows the compact tile of the J1 board: tracking number, route, driver.
 */
export default class OrderKanbanCardComponent extends Component {
    @service orderActions;
    @service canvasShell;

    get isCompact() {
        return this.canvasShell.isCanvas === true;
    }

    get pickupLabel() {
        const payload = this.args.card?.payload;
        return placeLabel(payload?.isMultiDrop ? payload.firstWaypoint : payload?.pickup);
    }

    get dropoffLabel() {
        const payload = this.args.card?.payload;
        return placeLabel(payload?.isMultiDrop ? payload.lastWaypoint : payload?.dropoff);
    }

    get isFailed() {
        return ALERT_STATUSES.includes(this.args.card?.status);
    }

    /** Stale GPS or a failed order: edged in red (J1). */
    get isAlert() {
        return this.isFailed || this.args.card?.tracker_data?.insights?.is_location_stale === true;
    }

    /** The tile's right-hand time: done at, else the ETA, else that there is none. */
    get timeLabel() {
        const card = this.args.card;
        if (card?.status === 'completed') {
            const done = clock(card.updated_at);
            return done ? `${done} ✓` : '✓';
        }

        const eta = clock(card?.tracker_data?.eta?.completion_at);
        return eta ? `ETA ${eta}` : 'no ETA';
    }
}
