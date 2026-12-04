import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { task } from 'ember-concurrency';

/**
 * <Widget::KpiCard @slug="orders_created" @period="today" @title="Orders today" @caption="created since 00:00" />
 *
 * One card of the dashboard's KPI strip (S2, C2_Dashboard): a label, a big
 * number and a caption beside it. Backed by `/fleet-ops/metrics/{slug}`.
 *
 * - `@ofSlug` a second metric shown as the denominator: "2 / 5".
 * - `@period` the metrics API window (`today`, `7d`, …); omitted for live counts.
 * - `@tone` `info` or `warn` colours the number (and `warn` the card's border).
 *
 * It reloads when `@period` changes.
 */
export default class WidgetKpiCardComponent extends Component {
    @service fetch;
    @tracked value = null;
    @tracked total = null;
    @tracked error = null;

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    get hasValue() {
        return this.value !== null && this.value !== undefined;
    }

    get hasTotal() {
        return this.total !== null && this.total !== undefined;
    }

    get toneClass() {
        return this.args.tone ? `is-${this.args.tone}` : '';
    }

    metric(slug) {
        const params = { compare: false };
        if (this.args.period) {
            params.period = this.args.period;
        }
        return this.fetch.get(`fleet-ops/metrics/${slug}`, params);
    }

    @task({ restartable: true }) *load() {
        try {
            const [value, total] = yield Promise.all([this.metric(this.args.slug), this.args.ofSlug ? this.metric(this.args.ofSlug) : null]);
            this.value = value?.value ?? 0;
            this.total = total ? (total.value ?? 0) : null;
            this.error = null;
        } catch (error) {
            this.error = error?.message ?? 'Failed to load metric';
        }
    }

    @action reload() {
        this.load.perform();
    }
}
