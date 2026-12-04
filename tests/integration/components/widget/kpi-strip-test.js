import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, findAll } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import Service from '@ember/service';
import { setupIntl } from 'ember-intl/test-support';

class StubFetchService extends Service {
    calls = [];

    async get(url, params) {
        this.calls.push([url, params]);
        return { value: 1 };
    }
}

module('Integration | Component | widget/kpi-strip', function (hooks) {
    setupRenderingTest(hooks);
    setupIntl(hooks, 'en-us');

    hooks.beforeEach(function () {
        this.owner.register('service:fetch', StubFetchService);
        this.fetch = this.owner.lookup('service:fetch');
    });

    test('it is a bare widget of five cards; only orders follow the period', async function (assert) {
        await render(hbs`<Widget::KpiStrip @metricPeriod="7d" />`);

        assert.dom('.fleetops-kpi-strip').hasClass('fb-widget-bare');
        assert.deepEqual(
            findAll('[data-test-kpi-card]').map((card) => card.dataset.testKpiCard),
            ['orders_created', 'active_live_orders', 'drivers_online', 'orders_unscheduled', 'stale_gps']
        );
        assert.dom('[data-test-kpi-card="orders_created"] .fleetops-kpi-card-label').hasText('Orders this week');
        const periods = this.fetch.calls.filter(([, params]) => params.period).map(([url, params]) => [url, params.period]);
        assert.deepEqual(periods, [['fleet-ops/metrics/orders_created', '7d']]);
    });

    test('without a period it reports today, and an unknown one is labelled as today', async function (assert) {
        await render(hbs`<Widget::KpiStrip />`);
        assert.dom('[data-test-kpi-card="orders_created"] .fleetops-kpi-card-label').hasText('Orders today');

        await render(hbs`<Widget::KpiStrip @metricPeriod="90d" />`);
        assert.dom('[data-test-kpi-card="orders_created"] .fleetops-kpi-card-label').hasText('Orders today');
    });
});
