import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task, timeout } from 'ember-concurrency';
import { PAPERS_ENDPOINTS, FILTERS, formatPaperDate, dateLocale } from '../../utils/vehicle-papers';

const PAGE_SIZE = 25;

/**
 * Maintenance › Papers: every vehicle against the kinds of paper it needs, worst first
 * (ended, missing, ending soon, then in order). The counts are also the filters. A cell
 * opens a drawer to renew or add that paper in place, and the page stays where it was.
 *
 * Read from `GET vehicle-documents/overview?filter=&query=&page=&limit=`.
 * `@filter`, `@query` and `@page` come from the route's query params.
 */
export default class VehiclePapersFleetComponent extends Component {
    @service fetch;
    @service intl;
    @service vehiclePapers;

    @tracked kinds = [];
    @tracked vehicles = [];
    @tracked counts = { ended: 0, missing: 0, ending: 0, valid: 0, attention: 0, total_vehicles: 0 };
    @tracked meta = { total: 0, page: 1, limit: PAGE_SIZE };
    @tracked configured = true;
    /** Kinds are saved, but every one is "Not needed", so no vehicle is held to any. */
    @tracked noneNeeded = false;
    @tracked loaded = false;
    @tracked loadFailed = false;
    @tracked searchText = this.args.query ?? '';
    @tracked selected = null; // { vehicle, kind, cell }

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    get drawerItems() {
        return this.selected ? [this.selected] : [];
    }

    get filter() {
        return FILTERS.includes(this.args.filter) ? this.args.filter : 'all';
    }

    get page() {
        return Math.max(1, parseInt(this.args.page, 10) || 1);
    }

    get query() {
        return this.args.query ?? '';
    }

    get locale() {
        return dateLocale(this.intl);
    }

    /** The longest amber window among the kinds: "Ending in the next 60 days". */
    get warnWindow() {
        const days = this.kinds.filter((kind) => kind.ends !== false).map((kind) => Number(kind.warn_days) || 0);
        return days.length ? Math.max(...days) : 30;
    }

    get kpis() {
        const { counts } = this;
        return [
            { filter: 'ended', status: 'expired', label: this.intl.t('vehicle-documents.status-expired'), value: counts.ended },
            { filter: 'missing', status: 'missing', label: this.intl.t('vehicle-documents.status-missing'), value: counts.missing },
            { filter: 'ending', status: 'expiring', label: this.intl.t('vehicle-papers.fleet.kpi-ending', { days: this.warnWindow }), value: counts.ending },
            {
                filter: 'all',
                status: 'valid',
                label: this.intl.t('vehicle-papers.fleet.kpi-in-order'),
                value: counts.valid,
                sub: this.intl.t('vehicle-papers.fleet.kpi-of', { count: counts.total_vehicles }),
            },
        ].map((kpi) => ({ ...kpi, isOn: kpi.filter !== 'all' && kpi.filter === this.filter }));
    }

    get chips() {
        const { counts } = this;
        return [
            { filter: 'all', label: this.intl.t('vehicle-papers.fleet.filter-all'), value: counts.total_vehicles },
            { filter: 'attention', label: this.intl.t('vehicle-papers.fleet.filter-attention'), value: counts.attention },
            { filter: 'ending', label: this.intl.t('vehicle-documents.status-expiring'), value: counts.ending },
            { filter: 'ended', label: this.intl.t('vehicle-documents.status-expired'), value: counts.ended },
            { filter: 'missing', label: this.intl.t('vehicle-documents.status-missing'), value: counts.missing },
        ].map((chip) => ({ ...chip, isOn: chip.filter === this.filter }));
    }

    get filterLabel() {
        return this.chips.find((chip) => chip.isOn)?.label;
    }

    get rows() {
        return this.vehicles.map((vehicle) => ({
            vehicle,
            makeModel: [vehicle.make, vehicle.model].filter(Boolean).join(' ') || vehicle.display_name || null,
            cells: this.kinds.map((kind) => this.presentCell(vehicle, kind)),
        }));
    }

    presentCell(vehicle, kind) {
        const cell = vehicle.cells?.[kind.id] ?? { status: 'not_needed' };
        const status = cell.status ?? 'not_needed';
        const date = cell.expires_at ? formatPaperDate(cell.expires_at, this.locale) : null;
        let text = null;
        if (status === 'valid' && date) text = this.intl.t('vehicle-papers.valid-to', { date });
        if (status === 'expiring' && date) text = this.intl.t('vehicle-papers.fleet.cell-ends', { date });
        if (status === 'expired' && date) text = this.intl.t('vehicle-papers.fleet.cell-ended', { date });
        const isSelected = this.selected?.vehicle?.id === vehicle.id && this.selected?.kind?.id === kind.id;
        return { kind, cell, status, text, isNeeded: status !== 'not_needed', isSelected, label: `${kind.name}: ${text ?? this.intl.t(`vehicle-documents.status-${status}`)}` };
    }

    /** All in order: "All 48 vehicles have every paper they need." */
    get allInOrder() {
        return this.loaded && this.filter === 'all' && !this.query && this.counts.total_vehicles > 0 && !this.counts.ended && !this.counts.missing && !this.counts.ending;
    }

    get emptyText() {
        if (this.query) {
            return this.intl.t('vehicle-papers.fleet.empty-search', { query: this.query });
        }
        return this.intl.t(`vehicle-papers.fleet.empty-${this.filter}`);
    }

    get pageCount() {
        return Math.max(1, Math.ceil((this.meta.total || 0) / (this.meta.limit || PAGE_SIZE)));
    }

    get pageText() {
        const limit = this.meta.limit || PAGE_SIZE;
        const from = this.meta.total ? (this.page - 1) * limit + 1 : 0;
        const to = Math.min(this.meta.total || 0, this.page * limit);
        return this.intl.t('vehicle-papers.fleet.page', { from, to, total: this.meta.total || 0 });
    }

    @task({ restartable: true }) *load() {
        try {
            const response = yield this.fetch.get(PAPERS_ENDPOINTS.overview, { filter: this.filter, query: this.query, page: this.page, limit: PAGE_SIZE }, { namespace: 'int/v1' });
            this.kinds = response.kinds ?? [];
            this.vehicles = response.vehicles ?? [];
            this.counts = { ended: 0, missing: 0, ending: 0, valid: 0, attention: 0, total_vehicles: 0, ...(response.counts ?? {}) };
            this.meta = { total: 0, page: this.page, limit: PAGE_SIZE, ...(response.meta ?? {}) };
            this.configured = response.configured !== false && this.kinds.length > 0;
            this.noneNeeded = response.configured !== false && this.kinds.length === 0;
            this.loadFailed = false;
        } catch (error) {
            this.loadFailed = true;
        } finally {
            this.loaded = true;
        }
    }

    change(params) {
        this.args.onChangeParams?.(params);
        // The route's query params change on the next render; read them then.
        this.reload.perform();
    }

    @task({ restartable: true }) *reload() {
        yield timeout(0);
        yield this.load.perform();
    }

    @task({ restartable: true }) *search(event) {
        this.searchText = event.target.value;
        yield timeout(300);
        this.change({ query: this.searchText.trim(), page: 1 });
    }

    @action setFilter(filter) {
        this.selected = null;
        this.change({ filter, page: 1 });
    }

    @action goToPage(page) {
        if (page < 1 || page > this.pageCount) {
            return;
        }
        this.selected = null;
        this.change({ page });
    }

    @action open(row, cell) {
        if (!cell.isNeeded && cell.status === 'not_needed') {
            return;
        }
        this.selected = { vehicle: row.vehicle, kind: cell.kind, cell: cell.cell };
    }

    @action close() {
        this.selected = null;
    }

    @action async saved() {
        this.selected = null;
        await this.load.perform();
        this.vehiclePapers.refreshCount();
    }
}
