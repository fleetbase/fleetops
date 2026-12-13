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
 * windows and lateness. Orders dragged onto a route are placed on it by hand.
 * The footer goes back to Plan, re-runs, discards, or moves on to Commit.
 *
 * @arg view                 - routes | timeline
 * @arg rows / timeline / unplaced / selectedStop / warnings / runMessage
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
}
