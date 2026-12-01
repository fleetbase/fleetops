import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { task, timeout } from 'ember-concurrency';

/**
 * Operations › Delivery attempts: every failed delivery across the organisation's orders, so
 * dispatch can report on them. Filters by date range, driver, reason and outcome; each row
 * opens its order.
 *
 * Read from `GET int/v1/delivery-attempts` (from, to, driver, reason, outcome, page, limit).
 */
export default class DeliveryAttemptsReportComponent extends Component {
    @service fetch;
    @service hostRouter;
    @service intl;

    @tracked attempts = [];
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
        // The last 7 days, to start with.
        const today = new Date();
        const weekAgo = new Date(today.getTime() - 6 * 24 * 60 * 60 * 1000);
        this.to = this.#day(today);
        this.from = this.#day(weekAgo);
        this.load.perform();
    }

    #day(date) {
        return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
    }

    get reasonOptions() {
        return Object.entries(this.reasons).map(([value, label]) => ({ value, label }));
    }

    get outcomeOptions() {
        return [...Object.entries(this.outcomes).map(([value, label]) => ({ value, label })), { value: 'none', label: this.intl.t('delivery-attempts-report.undecided') }];
    }

    get rows() {
        return this.attempts.map((attempt) => ({
            ...attempt,
            outcomeLabel: attempt.outcome ? (this.outcomes[attempt.outcome] ?? attempt.outcome) : null,
            waiting: attempt.status === 'awaiting_dispatch',
        }));
    }

    get hasPrevious() {
        return this.meta.page > 1;
    }

    get hasNext() {
        return this.meta.page < this.meta.last_page;
    }

    @task({ restartable: true }) *load() {
        yield timeout(150);
        const query = { page: this.page, limit: 50 };
        if (this.from) query.from = this.from;
        if (this.to) query.to = this.to;
        if (this.driver) query.driver = this.driver.id;
        if (this.reason) query.reason = this.reason;
        if (this.outcome) query.outcome = this.outcome;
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
        if (attempt.order) {
            this.hostRouter.transitionTo('console.fleet-ops.operations.orders.index.details', attempt.order);
        }
    }
}
