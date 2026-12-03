import Component from '@glimmer/component';
import { inject as service } from '@ember/service';

/** A place's short label: its name, else its street address. */
function placeLabel(place) {
    return place?.name || place?.street1 || place?.address || '—';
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
}
