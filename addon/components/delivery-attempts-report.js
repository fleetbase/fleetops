import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { htmlSafe } from '@ember/template';
import { task, timeout } from 'ember-concurrency';

/** The order the parcel's outcomes are stacked in, with their bar colours. */
const OUTCOME_ORDER = [
    { value: 'try_later', color: '#60A5FA' },
    { value: 'neighbour', color: '#34D399' },
    { value: 'safe_place', color: '#A7F3D0' },
    { value: 'depot', color: '#F59E0B' },
    { value: 'reschedule', color: '#C4B5FD' },
    { value: 'none', color: '#6B7280' },
];

const DECIDED_ORDER = ['driver', 'dispatch', 'fallback'];

/**
 * Analytics › Delivery attempts: every failed delivery across the organisation's orders, for
 * looking back. Filters by date range, driver, reason and outcome; four figures and three
 * breakdowns over the filtered set; a paged table whose rows open their order; CSV export.
 *
 *   GET int/v1/delivery-attempts          the page of attempts (from, to, driver, reason, outcome, page, limit)
 *   GET int/v1/delivery-attempts/summary  the figures and breakdowns, same filters
 *   GET int/v1/delivery-attempts/export   CSV, same filters
 */
export default class DeliveryAttemptsReportComponent extends Component {
    @service fetch;
    @service hostRouter;
    @service intl;
    @service notifications;

    @tracked attempts = [];
    @tracked summary = null;
    @tracked reasons = {};
    @tracked outcomes = {};
    @tracked meta = { total: 0, page: 1, last_page: 1 };
    @tracked from = null;
    @tracked to = null;
    @tracked driver = null;
    @tracked reason = null;
    @tracked outcome = null;
    @tracked page = 1;

    constructor() {
        super(...arguments);
        // From the first of last month to today, to start with.
        const today = new Date();
        const start = new Date(today.getFullYear(), today.getMonth() - 1, 1);
        this.to = this.#day(today);
        this.from = this.#day(start);
        this.reload();
    }

    #day(date) {
        return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
    }

    get filters() {
        const query = {};
        if (this.from) query.from = this.from;
        if (this.to) query.to = this.to;
        if (this.driver) query.driver = this.driver.id;
        if (this.reason) query.reason = this.reason;
        if (this.outcome) query.outcome = this.outcome;
        return query;
    }

    get reasonOptions() {
        return Object.entries(this.reasons).map(([value, label]) => ({ value, label, selected: this.reason === value }));
    }

    get outcomeOptions() {
        return [...Object.entries(this.outcomes).map(([value, label]) => ({ value, label })), { value: 'none', label: this.intl.t('delivery-attempts-report.undecided') }].map((item) => ({
            ...item,
            selected: this.outcome === item.value,
        }));
    }

    get rows() {
        return this.attempts.map((attempt) => ({
            ...attempt,
            outcomeLabel: attempt.outcome ? (this.outcomes[attempt.outcome] ?? attempt.outcome_label ?? attempt.outcome) : null,
            waiting: attempt.status === 'awaiting_dispatch' && !attempt.outcome,
        }));
    }

    get hasPrevious() {
        return this.meta.page > 1;
    }

    get hasNext() {
        return this.meta.page < this.meta.last_page;
    }

    get total() {
        return this.summary?.total ?? this.meta.total ?? 0;
    }

    get hasAttempts() {
        return this.total > 0;
    }

    /* The four figures. */

    #percent(value) {
        return value === null || value === undefined ? '—' : `${Number(value).toLocaleString(undefined, { maximumFractionDigits: 1 })}%`;
    }

    get rateText() {
        return this.#percent(this.summary?.rate);
    }

    get previousRateText() {
        const previous = this.summary?.previous;
        if (!previous || previous.rate === null || previous.rate === undefined) {
            return null;
        }
        const rate = this.#percent(previous.rate);
        const [fy, fm, fd] = previous.from.split('-').map(Number);
        const [ty, tm, td] = previous.to.split('-').map(Number);
        const lastOfMonth = new Date(ty, tm, 0).getDate();
        // A whole calendar month reads as its name; anything else as the days before.
        if (fd === 1 && fy === ty && fm === tm && td === lastOfMonth) {
            const month = new Date(fy, fm - 1, 1).toLocaleString(this.intl.primaryLocale ?? undefined, { month: 'long' });
            return this.intl.t('delivery-attempts-report.was-in-month', { rate, month });
        }
        return this.intl.t('delivery-attempts-report.was-days-before', { rate, days: previous.days });
    }

    get deliveredLaterText() {
        return this.#percent(this.summary?.delivered_later);
    }

    get answerText() {
        const seconds = this.summary?.answer_median_s;
        if (seconds === null || seconds === undefined) {
            return '—';
        }
        if (seconds < 60) {
            return this.intl.t('delivery-attempts-report.seconds', { count: Math.round(seconds) });
        }
        if (seconds < 3600) {
            return this.intl.t('delivery-attempts-report.minutes', { count: Math.round(seconds / 60) });
        }
        return this.intl.t('delivery-attempts-report.hours', { count: Math.round((seconds / 3600) * 10) / 10 });
    }

    /* The breakdowns. */

    get byReason() {
        const counts = this.summary?.by_reason ?? {};
        const labels = this.summary?.reasons ?? this.reasons;
        const entries = Object.entries(counts).filter(([, count]) => count > 0);
        const max = Math.max(1, ...entries.map(([, count]) => count));
        return entries
            .sort(([a, x], [b, y]) => (a === 'other') - (b === 'other') || y - x)
            .map(([value, count]) => ({
                value,
                label: labels[value] ?? value,
                count,
                style: htmlSafe(`width: ${Math.max(1, Math.round((count / max) * 100))}%`),
            }));
    }

    get byOutcome() {
        const counts = this.summary?.by_outcome ?? {};
        const total = Object.values(counts).reduce((sum, count) => sum + count, 0);
        if (!total) {
            return [];
        }
        return OUTCOME_ORDER.filter(({ value }) => counts[value] > 0).map(({ value, color }) => ({
            value,
            count: counts[value],
            label: this.intl.t(`delivery-attempts-report.outcome-short.${value}`),
            swatch: htmlSafe(`background: ${color}`),
            style: htmlSafe(`width: ${(counts[value] / total) * 100}%; background: ${color}`),
        }));
    }

    get outcomeAriaLabel() {
        return this.byOutcome.map((item) => `${item.label} ${item.count}`).join(', ');
    }

    get decidedBy() {
        const counts = this.summary?.by_decided_by ?? {};
        return DECIDED_ORDER.filter((value) => counts[value] > 0)
            .map((value) => `${this.intl.t(`delivery-attempts-report.decided-short.${value}`)} ${counts[value]}`)
            .join(' · ');
    }

    get byDriver() {
        const overall = this.summary?.rate;
        return (this.summary?.by_driver ?? []).slice(0, 5).map((driver) => ({
            ...driver,
            rateText: this.#percent(driver.rate),
            // Well above the organisation's rate stands out.
            high: Boolean(overall) && driver.rate !== null && driver.rate >= overall * 1.5,
        }));
    }

    /* Loading. */

    @task({ restartable: true }) *load() {
        yield timeout(150);
        const query = { ...this.filters, page: this.page, limit: 50 };
        try {
            const response = yield this.fetch.get('delivery-attempts', query, { namespace: 'int/v1' });
            const attempts = response?.attempts ?? [];
            this.attempts = attempts;
            this.reasons = response?.reasons ?? {};
            this.outcomes = response?.outcomes ?? {};
            this.meta = response?.meta ?? { total: attempts.length, page: 1, last_page: 1 };
        } catch (error) {
            this.attempts = [];
        }
    }

    @task({ restartable: true }) *loadSummary() {
        yield timeout(150);
        try {
            this.summary = yield this.fetch.get('delivery-attempts/summary', this.filters, { namespace: 'int/v1' });
        } catch (error) {
            this.summary = null;
        }
    }

    @task *exportCsv() {
        try {
            yield this.fetch.download('delivery-attempts/export', this.filters, {
                namespace: 'int/v1',
                fileName: `delivery-attempts-${this.from ?? 'all'}-${this.to ?? 'today'}.csv`,
                mimeType: 'text/csv',
            });
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @action setFrom(event) {
        this.from = event.target.value || null;
        this.reload();
    }

    @action setTo(event) {
        this.to = event.target.value || null;
        this.reload();
    }

    @action setDriver(driver) {
        this.driver = driver ?? null;
        this.reload();
    }

    @action setReason(event) {
        this.reason = event.target.value || null;
        this.reload();
    }

    @action setOutcome(event) {
        this.outcome = event.target.value || null;
        this.reload();
    }

    @action reload() {
        this.page = 1;
        this.load.perform();
        this.loadSummary.perform();
    }

    @action previousPage() {
        this.page = Math.max(1, this.page - 1);
        this.load.perform();
    }

    @action nextPage() {
        this.page = this.page + 1;
        this.load.perform();
    }

    @action openOrder(attempt) {
        const id = attempt.order_public_id ?? attempt.order;
        if (id) {
            this.hostRouter.transitionTo('console.fleet-ops.operations.orders.index.details', id);
        }
    }
}
