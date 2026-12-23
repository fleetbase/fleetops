import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';

/**
 * Orchestrator::ReviewStep
 *
 * The canvas window's Review step (O3, O3b), docked under the map that shows
 * the plan. Routes: one row per route with Accept / Reject, its figures and
 * issues; a row opens to its stops (loads first when pickups go first).
 * Timeline: the day per driver, stops sized by service time, shift bounds,
 * windows and lateness. Board: a column per route (Unplaced first, with each
 * order's reason) of cards in stop order; a card dragged to another column is
 * placed on that route by hand. Orders dragged onto a route are placed on it
 * by hand in every view. Routes compares each route with the driver's route
 * already on the day (`changes`).
 * The footer goes back to Plan, re-runs, discards, or moves on to Commit.
 *
 * @arg view                 - routes | timeline | board
 * @arg rows / timeline / unplaced / selectedStop / warnings / runMessage
 * @arg changes              - { [vehicleId]: { isNew, label, title, later } } against the day's routes
 * @arg isComparing          - The day's routes are loading
 * @arg acceptedCount / routeCount / acceptedOrderCount / rejectedOrderCount / phaseCount
 * @arg dayLabel / isRunning
 * @arg onSetView(view) / onToggleRejected(vehicleId, rejected) / onSelectStop(vehicleId, orderId)
 * @arg onBack() / onNext() / onRerun() / onDiscard() / onRerunUnplaced() / onDismissMessage()
 * @arg onDropOnVehicle(vehicleId, driverId, event) / onDragOver(event) / onDragStart(order, event)
 */
export default class OrchestratorReviewStepComponent extends Component {
    @tracked expandedId = null;
    @tracked showWindows = true;
    @tracked dropTarget = null;

    get usedRows() {
        return (this.args.rows ?? []).filter((row) => !row.unused);
    }

    /** The open row: the one clicked, else the one whose stop is chosen. */
    get openId() {
        return this.expandedId ?? this.args.selectedStop?.vehicleId ?? null;
    }

    get windowRowId() {
        return this.args.selectedStop?.vehicleId ?? this.expandedId ?? this.usedRows[0]?.vehicleId ?? null;
    }

    get views() {
        const view = this.args.view ?? 'routes';
        return ['routes', 'timeline', 'board'].map((id) => ({ id, checked: view === id }));
    }

    /** Whether the plan's routes can be compared with the day's (loaded, or loading). */
    get canCompare() {
        return Boolean(this.args.isComparing) || Object.keys(this.args.changes ?? {}).length > 0;
    }

    /** Board: one column per route (and per ticked vehicle left empty), its stops as cards. */
    get boardColumns() {
        const selected = this.args.selectedStop;
        return (this.args.rows ?? []).map((row) => ({
            row,
            cards: (row.stops ?? []).map((stop) => ({
                ...stop,
                selected: selected?.vehicleId === row.vehicleId && selected?.orderId === stop.orderId,
                badge: stop.late ? 'late' : stop.overridden ? 'by-hand' : null,
            })),
        }));
    }

    /** The chosen stop with its route, for the strip under the timeline and board. */
    get selectedDetail() {
        const selected = this.args.selectedStop;
        if (!selected) return null;
        const row = (this.args.rows ?? []).find((candidate) => candidate.vehicleId === selected.vehicleId);
        const stop = row?.stops?.find((candidate) => candidate.orderId === selected.orderId);
        return stop ? { row, stop } : null;
    }

    @action clearStop() {
        const selected = this.args.selectedStop;
        if (selected) this.args.onSelectStop?.(selected.vehicleId, selected.orderId);
    }

    get messages() {
        return [this.args.runMessage, ...(this.args.warnings ?? [])].filter(Boolean);
    }

    @action toggleRow(row) {
        this.expandedId = this.openId === row.vehicleId ? null : row.vehicleId;
    }

    @action accept(row, event) {
        event?.stopPropagation();
        this.args.onToggleRejected?.(row.vehicleId, false);
    }

    @action reject(row, event) {
        event?.stopPropagation();
        this.args.onToggleRejected?.(row.vehicleId, true);
    }

    @action pickStop(row, stop, event) {
        event?.stopPropagation();
        this.args.onSelectStop?.(row.vehicleId, stop.orderId);
    }

    @action toggleWindows() {
        this.showWindows = !this.showWindows;
    }

    @action dragOver(row, event) {
        if (row.unused && !row.vehicle) return;
        this.args.onDragOver?.(event);
        this.dropTarget = row.vehicleId;
    }

    @action dragLeave() {
        this.dropTarget = null;
    }

    @action drop(row, event) {
        this.dropTarget = null;
        this.args.onDropOnVehicle?.(row.vehicleId, row.driverId, event);
    }

    @action dragUnplaced(item, event) {
        if (item.order) this.args.onDragStart?.(item.order, event);
    }

    /** Board: a card picked up to move to another route. */
    @action dragCard(card, event) {
        event.stopPropagation();
        if (card.order) this.args.onDragStart?.(card.order, event);
    }
}
