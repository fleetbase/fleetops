import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import { format as formatDate } from 'date-fns';
import OrchestratorImportComponent from '../modals/orchestrator-import';
import { rescheduleRow } from '../../utils/reschedule-orders';

/** Fields a dispatcher can fix in place when the server check fails them: plain text. */
const FIXABLE = new Set([
    'dropoff_street1',
    'dropoff_city',
    'dropoff_postal_code',
    'pickup_street1',
    'pickup_city',
    'scheduled_at',
    'time_window_start',
    'time_window_end',
    'weight_kg',
    'volume_m3',
    'parcels',
    'priority',
    'service_time_min',
    'cod_amount',
    'dropoff_lat',
    'dropoff_lng',
    'pickup_lat',
    'pickup_lng',
]);

const FILTERS = ['all', 'errors', 'multi'];

/** The order a row belongs to: rows of one multi-stop order share its reference. */
function orderKeyOf(row) {
    return String(row.order_ref || row._rowIndex);
}

/**
 * Orchestrator::ImportSheet
 *
 * The Orchestrator import (upload → map columns → preview) as a sheet beside
 * the canvas window (O1, O1b). It keeps the modal's parsing and mapping and
 * adds: the server's row check (`import-orders` with `validate_only`) before
 * Import is enabled, its per-row and per-field errors, inline fixes of plain
 * text fields, and the window's day for rows without a date. Ticked rows (else every
 * row) can be moved to another day and time before importing (Reschedule…).
 *
 * @arg day        - Y-m-d the pool is for
 * @arg dayLabel   - e.g. "Mon 14 Dec"
 * @arg file       - a spreadsheet dropped on the window, parsed at once
 * @arg onClose()
 * @arg onImported(result)
 */
export default class OrchestratorImportSheetComponent extends OrchestratorImportComponent {
    /** Server outcomes by `_rowIndex`: { status, reason, errors } */
    @tracked outcomes = {};
    @tracked checked = false;
    @tracked filter = 'all';
    @tracked query = '';
    @tracked edited = new Set();
    /** Ticked orders, by orderKeyOf. */
    @tracked ticked = new Set();
    @tracked rescheduleOpen = false;
    batchId = null;

    constructor() {
        super(...arguments);
        if (this.args.file instanceof File) {
            this._setFile(this.args.file);
            if (this.selectedFile) {
                this.parseFile.perform();
            }
        }
    }

    // The modal's footer lives in modalsManager; the sheet has its own.
    _syncFooterButtons() {}

    get steps() {
        const order = ['upload', 'map', 'preview'];
        const at = order.indexOf(this.step);
        return order.map((id, index) => ({ id, number: index + 1, label: this.intl.t(`orchestrator.import-step-${id}`), active: index === at, done: index < at }));
    }

    get title() {
        return this.selectedFile ? this.intl.t('orchestrator.canvas.import-file', { name: this.selectedFile.name }) : this.intl.t('orchestrator.import-orders');
    }

    get isPreview() {
        return this.step === 'preview';
    }

    /** Mapped columns as "Field ← Column" chips. */
    get mappedChips() {
        return this.columnMappings.filter((m) => m.mappedColumn).map((m) => ({ label: m.label, column: m.mappedColumn }));
    }

    get hasWindow() {
        return this.columnMappings.some((m) => (m.key === 'time_window_start' || m.key === 'time_window_end') && m.mappedColumn);
    }

    get hasWeight() {
        return this.columnMappings.some((m) => m.key === 'weight_kg' && m.mappedColumn);
    }

    get columnCount() {
        return 12 + (this.hasWindow ? 1 : 0) + (this.hasWeight ? 1 : 0) + 1;
    }

    /** Each group of the preview with its rows and the worst outcome among them. */
    get groups() {
        const byKey = new Map();
        for (const row of this.mappedRows ?? []) {
            const key = row.order_ref || row._rowIndex;
            if (!byKey.has(key)) byKey.set(key, []);
            byKey.get(key).push(row);
        }
        const rowsList = [...byKey.values()];
        const q = this.query.trim().toLowerCase();
        return this.previewGroups
            .map((group, index) => {
                const rows = rowsList[index] ?? [];
                const failures = rows
                    .map((row) => ({ row, outcome: this.outcomes[row._rowIndex] }))
                    .filter(({ row, outcome }) => outcome?.status === 'failed' || row._error)
                    .map(({ row, outcome }) => {
                        const errors = Object.entries(outcome?.errors ?? {});
                        const fields = errors.length ? errors.map(([field, message]) => ({ field, message, fixable: FIXABLE.has(field), value: row[field] ?? '' })) : [];
                        if (!fields.length && row._error) {
                            fields.push({ field: 'dropoff_street1', message: row._error, fixable: true, value: row.dropoff_street1 ?? '' });
                        }
                        return { row, index: row._rowIndex, reason: outcome?.reason ?? row._error, fields, edited: this.edited.has(row._rowIndex) };
                    });
                const first = rows[0] ?? {};
                const weight = rows.reduce((sum, row) => sum + (parseFloat(row.weight_kg) || 0), 0);
                const status = failures.length ? (failures.every((f) => f.edited) ? 'edited' : 'error') : this.checked ? 'valid' : 'unchecked';
                const tickKey = orderKeyOf(first);
                return {
                    ...group,
                    key: String(first._rowIndex ?? index),
                    tickKey,
                    ticked: this.ticked.has(tickKey),
                    number: index + 1,
                    rows,
                    failures,
                    status,
                    window: [first.time_window_start, first.time_window_end].filter(Boolean).join('–') || null,
                    weight: weight ? `${weight.toLocaleString()} kg` : null,
                    weightRaw: first.weight_kg,
                    weightOdd: rows.some((row) => row.weight_kg && !/^-?\d+(\.\d+)?$/.test(String(row.weight_kg).trim())),
                    isMulti: group.order_type === 'multi_waypoint' || rows.length > 1,
                };
            })
            .filter((group) => (this.filter === 'errors' ? group.failures.length : this.filter === 'multi' ? group.isMulti : true))
            .filter((group) => {
                if (!q) return true;
                return [group.order_ref, group.internal_id, group.pickup_street1, group.dropoff_street1, group.customer_name].some((v) =>
                    String(v ?? '')
                        .toLowerCase()
                        .includes(q)
                );
            });
    }

    get counts() {
        const all = this.previewGroups.length;
        const groups = this._allGroupsStatus();
        return {
            rows: (this.mappedRows ?? []).length,
            orders: all,
            errors: groups.filter((s) => s === 'error').length,
            ready: groups.filter((s) => s === 'valid' || s === 'edited').length,
            multi: this.previewGroups.filter((g) => g.order_type === 'multi_waypoint' || g.waypointCount > 1).length,
        };
    }

    _allGroupsStatus() {
        const byKey = new Map();
        for (const row of this.mappedRows ?? []) {
            const key = row.order_ref || row._rowIndex;
            const bad = this.outcomes[row._rowIndex]?.status === 'failed' || row._error;
            const state = bad ? (this.edited.has(row._rowIndex) ? 'edited' : 'error') : this.checked ? 'valid' : 'unchecked';
            const prev = byKey.get(key);
            byKey.set(key, prev === 'error' || state === 'error' ? 'error' : prev === 'edited' || state === 'edited' ? 'edited' : state);
        }
        return [...byKey.values()];
    }

    get filters() {
        const counts = this.counts;
        return FILTERS.map((id) => ({
            id,
            label: this.intl.t(`orchestrator.canvas.import-filter-${id}`),
            count: id === 'all' ? counts.orders : id === 'errors' ? counts.errors : counts.multi,
            active: this.filter === id,
        }));
    }

    /** Rows that would be imported: those the check passed (and fixed ones once checked again). */
    get importableRows() {
        const failedRefs = new Set();
        for (const row of this.mappedRows ?? []) {
            if (this.outcomes[row._rowIndex]?.status === 'failed' || row._error) {
                failedRefs.add(row.order_ref || row._rowIndex);
            }
        }
        return (this.mappedRows ?? []).filter((row) => !failedRefs.has(row.order_ref || row._rowIndex));
    }

    get importableOrderCount() {
        return this.counts.orders - this.counts.errors - this._allGroupsStatus().filter((s) => s === 'edited').length;
    }

    get hasEdits() {
        return this.edited.size > 0;
    }

    get canImport() {
        return this.checked && !this.hasEdits && this.importableRows.length > 0 && !this.check.isRunning && !this.importRows.isRunning;
    }

    /** Rows as sent: the window's day for rows without a date, so they land in its pool. */
    _rowsForServer(rows) {
        const day = this.args.day;
        return rows.map((row) => {
            const out = { ...row };
            delete out._error;
            if (day && !String(out.scheduled_at ?? '').trim()) {
                out.scheduled_at = day;
            }
            return out;
        });
    }

    // ── Steps ────────────────────────────────────────────────────────────────

    @action next() {
        if (this.step === 'upload') return this.parseFile.perform();
        if (this.step === 'map') return this.toPreview.perform();
    }

    @action back() {
        if (this.step === 'preview') this._setStep('map');
        else if (this.step === 'map') this._setStep('upload');
    }

    @task *toPreview() {
        yield this.buildPreview.perform();
        if (this.step === 'preview') {
            this.outcomes = {};
            this.edited = new Set();
            this.checked = false;
            yield this.check.perform();
        }
    }

    /** The server's row check: every row, nothing created. */
    @task({ restartable: true }) *check() {
        const rows = this.mappedRows ?? [];
        if (!rows.length) return;
        try {
            const result = yield this.fetch.post('fleet-ops/orchestrator/import-orders', { rows: this._rowsForServer(rows), validate_only: true });
            const outcomes = {};
            for (const outcome of result?.rows ?? []) {
                outcomes[outcome.row] = outcome;
            }
            this.outcomes = outcomes;
            this.checked = true;
            this.edited = new Set();
            // A row the server passed clears the browser's own "no drop-off" mark.
            this.mappedRows = rows.map((row) => (row._error && outcomes[row._rowIndex]?.status === 'valid' ? { ...row, _error: null } : row));
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    // ── Reschedule before importing ──────────────────────────────────────────

    /** The orders Reschedule moves: the ticked ones, else every one. */
    get rescheduleCount() {
        return this.ticked.size || this.previewGroups.length;
    }

    get allShownTicked() {
        const shown = this.groups;
        return shown.length > 0 && shown.every((group) => this.ticked.has(group.tickKey));
    }

    /** The day Reschedule starts on: the day after the pool's. */
    get rescheduleDay() {
        const date = new Date(`${this.args.day ?? formatDate(new Date(), 'yyyy-MM-dd')}T12:00:00`);
        date.setDate(date.getDate() + 1);
        return formatDate(date, 'yyyy-MM-dd');
    }

    @action toggleTick(key) {
        const ticked = new Set(this.ticked);
        if (ticked.has(key)) ticked.delete(key);
        else ticked.add(key);
        this.ticked = ticked;
    }

    @action toggleAllTicks() {
        const shown = this.groups.map((group) => group.tickKey);
        const ticked = new Set(this.ticked);
        if (this.allShownTicked) shown.forEach((key) => ticked.delete(key));
        else shown.forEach((key) => ticked.add(key));
        this.ticked = ticked;
    }

    @action toggleReschedule() {
        this.rescheduleOpen = !this.rescheduleOpen;
    }

    @action closeReschedule() {
        this.rescheduleOpen = false;
    }

    /** Move the ticked rows (else all) to the day and time chosen, then check them again on the server. */
    @action rescheduleRows(choice) {
        if (!choice?.day) return;
        const only = this.ticked.size ? this.ticked : null;
        let count = 0;
        this.mappedRows = (this.mappedRows ?? []).map((row) => {
            if (only && !only.has(orderKeyOf(row))) return row;
            count++;
            return rescheduleRow(row, choice);
        });
        this.rescheduleOpen = false;
        this.ticked = new Set();
        const day = formatDate(new Date(`${choice.day}T12:00:00`), 'EEE d MMM');
        this.notifications.success(this.intl.t('orchestrator.reschedule.import-done', { count, day }));
        this.check.perform();
    }

    @action setFilter(filter) {
        this.filter = filter;
    }

    @action search(event) {
        this.query = event.target.value;
    }

    /** Fix a field of a failed row in place; it is checked again before importing. */
    @action fixField(rowIndex, field, event) {
        const value = event.target.value;
        this.mappedRows = this.mappedRows.map((row) => {
            if (row._rowIndex !== rowIndex) return row;
            const next = { ...row, [field]: value };
            if (field === 'dropoff_street1' && String(value).trim()) next._error = null;
            return next;
        });
        const edited = new Set(this.edited);
        edited.add(rowIndex);
        this.edited = edited;
    }

    @task({ drop: true }) *importRows() {
        const rows = this.importableRows;
        if (!rows.length) {
            this.notifications.warning(this.intl.t('orchestrator.no-valid-rows'));
            return;
        }
        try {
            const result = yield this.fetch.post('fleet-ops/orchestrator/import-orders', {
                rows: this._rowsForServer(rows),
                import_batch_id: this.batchId ?? undefined,
                options: { mark_imported: true },
            });
            this.batchId = result?.import_batch_id ?? this.batchId;
            const created = result?.summary?.created ?? result?.created?.length ?? rows.length;
            this.notifications.success(this.intl.t('orchestrator.import-success', { count: created }));
            this.args.onImported?.(result);
        } catch (error) {
            this.notifications.serverError(error);
        }
    }
}
