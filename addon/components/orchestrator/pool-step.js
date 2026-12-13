import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';

const FILTERS = ['all', 'imported', 'by-hand', 'undated'];
const SPREADSHEET = /\.(csv|xlsx|xls)$/i;

/**
 * Orchestrator::PoolStep
 *
 * The canvas window's first step (O1): the day's pool of orders to plan.
 * Filter (imported / by hand / undated), search, tick orders to run on them
 * only, drop a spreadsheet to import into the day.
 *
 * @arg orders            - The day's unassigned orders
 * @arg dayLabel          - e.g. "Mon 14 Dec"
 * @arg undatedCount      - Orders in the pool with no date
 * @arg selectedOrderIds  - Set of ticked order public ids
 * @arg isLoading
 * @arg onToggle(order) / onClear() / onDragStart(order, event)
 * @arg onImport(file?)   - Open the import sheet, with a dropped file if any
 * @arg onRefresh() / onNext()
 * @arg formatTimeWindow(start, end) / getOrderStops(order) / orderKg(order)
 */
export default class OrchestratorPoolStepComponent extends Component {
    @service intl;
    @service hostRouter;

    @tracked filter = 'all';
    @tracked query = '';
    @tracked isDraggingFile = false;

    get filters() {
        const orders = this.args.orders ?? [];
        const counts = {
            all: orders.length,
            imported: orders.filter((o) => o.meta?.imported_via_orchestrator).length,
            'by-hand': orders.filter((o) => !o.meta?.imported_via_orchestrator).length,
            undated: orders.filter((o) => !o.scheduled_at).length,
        };
        return FILTERS.map((id) => ({ id, label: this.intl.t(`orchestrator.canvas.pool-filter-${id}`), count: counts[id], active: this.filter === id }));
    }

    get rows() {
        const q = this.query.trim().toLowerCase();
        const selected = this.args.selectedOrderIds ?? new Set();
        return (this.args.orders ?? [])
            .filter((order) => {
                if (this.filter === 'imported') return Boolean(order.meta?.imported_via_orchestrator);
                if (this.filter === 'by-hand') return !order.meta?.imported_via_orchestrator;
                if (this.filter === 'undated') return !order.scheduled_at;
                return true;
            })
            .map((order) => {
                const stops = this.args.getOrderStops?.(order) ?? [];
                const last = stops.at(-1);
                const kg = this.args.orderKg?.(order) ?? 0;
                return {
                    order,
                    id: order.public_id,
                    tracking: order.tracking ?? order.public_id,
                    address: last?.address ?? '',
                    stops: stops.length,
                    window: this.args.formatTimeWindow?.(order.time_window_start, order.time_window_end) ?? '',
                    weight: kg ? `${Math.round(kg).toLocaleString()} kg` : '',
                    imported: Boolean(order.meta?.imported_via_orchestrator),
                    selected: selected.has(order.public_id),
                };
            })
            .filter(
                (row) =>
                    !q ||
                    row.tracking.toLowerCase().includes(q) ||
                    row.address.toLowerCase().includes(q) ||
                    String(row.order.internal_id ?? '')
                        .toLowerCase()
                        .includes(q)
            );
    }

    get selectedCount() {
        return this.args.selectedOrderIds?.size ?? 0;
    }

    @action setFilter(filter) {
        this.filter = filter;
    }

    @action search(event) {
        this.query = event.target.value;
    }

    @action toggle(order, event) {
        event?.stopPropagation?.();
        this.args.onToggle?.(order);
    }

    @action openImport() {
        this.args.onImport?.();
    }

    @action newOrder() {
        return this.hostRouter.transitionTo('console.fleet-ops.operations.orders.index.new');
    }

    @action downloadTemplate() {
        window.open('https://flb-assets.s3.ap-southeast-1.amazonaws.com/import-templates/Fleetbase_Order_Import_Template.xlsx');
    }

    // A spreadsheet dropped on the window opens the import with it.
    @action dragOver(event) {
        if (![...(event.dataTransfer?.types ?? [])].includes('Files')) return;
        event.preventDefault();
        this.isDraggingFile = true;
    }

    @action dragLeave(event) {
        if (event.currentTarget.contains(event.relatedTarget)) return;
        this.isDraggingFile = false;
    }

    @action drop(event) {
        const file = event.dataTransfer?.files?.[0];
        this.isDraggingFile = false;
        if (!file) return;
        event.preventDefault();
        if (SPREADSHEET.test(file.name)) {
            this.args.onImport?.(file);
        }
    }
}
