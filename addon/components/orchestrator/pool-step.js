import Component from '@glimmer/component';
import { tracked, cached } from '@glimmer/tracking';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { format as formatDate } from 'date-fns';
import { resolveCardFields } from './order-pool';

const FILTERS = ['all', 'imported', 'by-hand', 'undated', 'to-fix'];
const SPREADSHEET = /\.(csv|xlsx|xls)$/i;
/** Card fields the row already shows in its own place. */
const ROW_FIELDS = new Set(['tracking', 'dropoff', 'customer']);

/** What an order lacks before the engine can plan it: a drop-off it can find, a time. */
export function orderProblems(order, stops) {
    const problems = [];
    const payload = order?.payload ?? {};
    const multi = Array.isArray(payload.waypoints) && payload.waypoints.length > 0 && !payload.pickup && !payload.dropoff;
    const hasDrop = multi ? stops.length > 0 : stops.some((stop) => stop.stopType === 'dropoff');
    if (!hasDrop) problems.push('no-dropoff');
    if (!order?.time_window_start && !order?.time_window_end && !order?.scheduled_at) problems.push('no-time');
    return problems;
}

/** The import an order came in with: its batch id, else the minute it was created. */
function importKey(order) {
    const batch = order?.meta?.import_batch_id;
    if (batch) return String(batch);
    const created = order?.created_at ? new Date(order.created_at) : null;
    return created && !isNaN(created.getTime()) ? `at:${formatDate(created, 'yyyy-MM-dd HH:mm')}` : 'unknown';
}

/**
 * Orchestrator::PoolStep
 *
 * The canvas window's first step (O1): the day's pool of orders to plan.
 * Filter (imported / by hand / undated / to fix), search, tick orders to run on
 * them only, drop a spreadsheet to import into the day. Imported orders are
 * grouped by their import (meta.import_batch_id), each tickable at once; an
 * order missing what the engine needs (a drop-off position, a time) is a
 * draft to fix. Card fields (the settings' choice) add lines to each row.
 *
 * @arg orders            - The day's unassigned orders
 * @arg dayLabel          - e.g. "Mon 14 Dec"
 * @arg undatedCount      - Orders in the pool with no date
 * @arg selectedOrderIds  - Set of ticked order public ids
 * @arg isLoading
 * @arg cardFields        - Card-field settings, or null for none beyond the row's own
 * @arg onToggle(order) / onClear() / onSetSelection(ids) / onDragStart(order, event)
 * @arg onCardFieldsSaved()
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
    @tracked cardFieldsOpen = false;
    @tracked rescheduleOpen = false;
    /** The card-field settings component in the popover, registered so its Save can be pressed here. */
    cardFieldsEditor = null;

    /** Every order of the pool with what its row shows, built once per change of the pool. */
    @cached
    get allRows() {
        const selected = this.args.selectedOrderIds ?? new Set();
        const cardFields = this.args.cardFields;
        return (this.args.orders ?? []).map((order) => {
            const stops = this.args.getOrderStops?.(order) ?? [];
            const last = stops.at(-1);
            const kg = this.args.orderKg?.(order) ?? 0;
            const problems = orderProblems(order, stops);
            const original = order.payload?.dropoff?.address ?? order.dropoff_name ?? '';
            return {
                order,
                id: order.public_id,
                tracking: order.tracking ?? order.public_id,
                address: last?.address ?? original,
                stops: stops.length,
                window: this.args.formatTimeWindow?.(order.time_window_start, order.time_window_end) ?? '',
                weight: kg ? `${Math.round(kg).toLocaleString()} kg` : '',
                weightSource: order.weight?.source ?? null,
                customer: order.customer?.name ?? null,
                imported: Boolean(order.meta?.imported_via_orchestrator),
                importKey: order.meta?.imported_via_orchestrator ? importKey(order) : null,
                problems: problems.map((code) => this.intl.t(`orchestrator.canvas.problem-${code}`)),
                toFix: problems.length > 0,
                fields: cardFields ? resolveCardFields(order, cardFields, this.intl).filter((field) => !ROW_FIELDS.has(field.key)) : [],
                selected: selected.has(order.public_id),
            };
        });
    }

    get filters() {
        const rows = this.allRows;
        const counts = {
            all: rows.length,
            imported: rows.filter((r) => r.imported).length,
            'by-hand': rows.filter((r) => !r.imported).length,
            undated: rows.filter((r) => !r.order.scheduled_at).length,
            'to-fix': rows.filter((r) => r.toFix).length,
        };
        return FILTERS.filter((id) => id !== 'to-fix' || counts[id] > 0 || this.filter === id).map((id) => ({
            id,
            label: this.intl.t(`orchestrator.canvas.pool-filter-${id}`),
            count: counts[id],
            active: this.filter === id,
            warn: id === 'to-fix',
        }));
    }

    get rows() {
        const q = this.query.trim().toLowerCase();
        return this.allRows
            .filter((row) => {
                if (this.filter === 'imported') return row.imported;
                if (this.filter === 'by-hand') return !row.imported;
                if (this.filter === 'undated') return !row.order.scheduled_at;
                if (this.filter === 'to-fix') return row.toFix;
                return true;
            })
            .filter(
                (row) =>
                    !q ||
                    row.tracking.toLowerCase().includes(q) ||
                    row.address.toLowerCase().includes(q) ||
                    String(row.customer ?? '')
                        .toLowerCase()
                        .includes(q) ||
                    String(row.order.internal_id ?? '')
                        .toLowerCase()
                        .includes(q)
            );
    }

    /**
     * The rows as the list shows them: under Imported, one group per earlier import of the
     * day (newest first) with its time and count; otherwise one group with no header.
     */
    get groups() {
        const rows = this.rows;
        if (this.filter !== 'imported') {
            return [{ id: 'all', header: false, rows }];
        }
        const byImport = new Map();
        for (const row of rows) {
            if (!byImport.has(row.importKey)) byImport.set(row.importKey, []);
            byImport.get(row.importKey).push(row);
        }
        return [...byImport.entries()]
            .map(([key, list]) => {
                const times = list.map((row) => new Date(row.order.created_at).getTime()).filter((time) => isFinite(time));
                const at = times.length ? Math.min(...times) : null;
                return {
                    id: key,
                    header: true,
                    rows: list,
                    at,
                    label: this.intl.t('orchestrator.canvas.import-batch', { time: at ? formatDate(new Date(at), 'HH:mm') : '—', count: list.length }),
                    byMinute: key.startsWith('at:'),
                    allSelected: list.every((row) => row.selected),
                };
            })
            .sort((a, b) => (b.at ?? 0) - (a.at ?? 0));
    }

    get selectedCount() {
        return this.args.selectedOrderIds?.size ?? 0;
    }

    @action setFilter(filter) {
        this.filter = filter;
    }

    /** Tick every order of an earlier import, or untick them when all are ticked. */
    @action tickImport(group) {
        const ids = new Set(this.args.selectedOrderIds ?? []);
        for (const row of group.rows) {
            group.allSelected ? ids.delete(row.id) : ids.add(row.id);
        }
        this.args.onSetSelection?.([...ids]);
    }

    @action openOrder(row, event) {
        event?.stopPropagation?.();
        return this.hostRouter.transitionTo('console.fleet-ops.operations.orders.index.details', row.id);
    }

    // ── Card fields (a popover over the list) ─────────────────────────────────

    /** Where Reschedule starts: the day after the pool's. */
    get nextDay() {
        const date = new Date(`${this.args.day ?? formatDate(new Date(), 'yyyy-MM-dd')}T12:00:00`);
        date.setDate(date.getDate() + 1);
        return formatDate(date, 'yyyy-MM-dd');
    }

    @action toggleReschedule() {
        this.rescheduleOpen = !this.rescheduleOpen;
        if (this.rescheduleOpen) this.cardFieldsOpen = false;
    }

    @action closeReschedule() {
        this.rescheduleOpen = false;
    }

    /** Reschedule the ticked orders; the popover closes once they have moved. */
    @action async reschedule(choice) {
        const moved = await this.args.onReschedule?.(choice);
        if (moved) this.rescheduleOpen = false;
    }

    @action toggleCardFields() {
        this.cardFieldsOpen = !this.cardFieldsOpen;
    }

    @action closeCardFields() {
        this.cardFieldsOpen = false;
    }

    @action cardFieldsKey(event) {
        if (event.key === 'Escape') {
            event.stopPropagation();
            this.cardFieldsOpen = false;
        }
    }

    @action registerCardFields(editor) {
        this.cardFieldsEditor = editor;
    }

    @action saveCardFields() {
        return this.cardFieldsEditor?.saveSettings?.perform();
    }

    @action cardFieldsSaved() {
        this.cardFieldsOpen = false;
        this.args.onCardFieldsSaved?.();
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
