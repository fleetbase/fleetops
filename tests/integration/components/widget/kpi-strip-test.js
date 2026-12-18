import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, settled, findAll } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import Service from '@ember/service';
import EmberRouter from '@ember/routing/router';
import { setupIntl } from 'ember-intl/test-support';

class KpiStripTestRouter extends EmberRouter {
    location = 'none';
    rootURL = '/';
    static dslCallbacks = [];
}

// Dashboard widgets use the host router, where the engine is mounted under console.fleet-ops.
KpiStripTestRouter.map(function () {
    this.route('console', { path: '/' }, function () {
        this.route('fleet-ops', function () {
            this.route('operations', { path: '/' }, function () {
                this.route('scheduler', function () {});
                this.route('orders', { path: '/' }, function () {});
            });
            this.route('management', { path: '/manage' }, function () {
                this.route('drivers', function () {});
            });
        });
    });
});

const METRICS = {
    orders_created: { value: 57, delta_pct: 12.5 },
    active_live_orders: { value: 4 },
    drivers_signed_on: { value: 2 },
    total_drivers: { value: 5 },
    orders_unscheduled: { value: 0 },
    stale_gps: { value: 1 },
};

class StubFetchService extends Service {
    calls = [];
    failWith = null;

    async get(url, params) {
        this.calls.push([url, params]);
        if (this.failWith) {
            throw this.failWith;
        }
        return { metrics: METRICS };
    }
}

module('Integration | Component | widget/kpi-strip', function (hooks) {
    setupRenderingTest(hooks);
    setupIntl(hooks, 'en-us');

    hooks.beforeEach(function () {
        this.owner.register('router:main', KpiStripTestRouter);
        this.owner.setupRouter();
        this.owner.register('service:fetch', StubFetchService);
        this.fetch = this.owner.lookup('service:fetch');
    });

    test('it is a bare widget of five cards that share one request', async function (assert) {
        this.set('period', '7d');
        await render(hbs`<Widget::KpiStrip @metricPeriod={{this.period}} />`);

        assert.dom('.fleetops-kpi-strip').hasClass('fb-widget-bare');
        assert.deepEqual(
            findAll('[data-test-kpi-card]').map((card) => [card.dataset.testKpiCard, card.querySelector('.fleetops-kpi-card-value').textContent.trim()]),
            [
                ['orders_created', '57'],
                ['active_live_orders', '4'],
                ['drivers_signed_on', '2 / 5'],
                ['orders_unscheduled', '0'],
                ['stale_gps', '1'],
            ]
        );
        assert.deepEqual(this.fetch.calls, [
            [
                'fleet-ops/metrics/batch',
                { slugs: 'orders_created,active_live_orders,drivers_signed_on,total_drivers,orders_unscheduled,stale_gps', compare: 'orders_created', period: '7d' },
            ],
        ]);

        this.set('period', '30d');
        await settled();
        assert.strictEqual(this.fetch.calls[1][1].period, '30d', 'a new period reloads');
        assert.dom('[data-test-kpi-card="orders_created"] .fleetops-kpi-card-label').hasText('Orders this month');
    });

    test('each card opens the page where its figure is worked on', async function (assert) {
        await render(hbs`<Widget::KpiStrip />`);

        assert.dom('[data-test-kpi-card="orders_unscheduled"] a').hasAttribute('href', /\/fleet-ops\/scheduler$/);
        assert.dom('[data-test-kpi-card="stale_gps"] a').hasAttribute('href', /\/fleet-ops\/manage\/drivers$/);
        assert.strictEqual(findAll('[data-test-kpi-card] a').length, 5);
    });

    test('without a period it reports today, and an unknown one is labelled as today', async function (assert) {
        await render(hbs`<Widget::KpiStrip />`);
        assert.dom('[data-test-kpi-card="orders_created"] .fleetops-kpi-card-label').hasText('Orders today');
        assert.strictEqual(this.fetch.calls[0][1].period, 'today');

        await render(hbs`<Widget::KpiStrip @metricPeriod="90d" />`);
        assert.dom('[data-test-kpi-card="orders_created"] .fleetops-kpi-card-label').hasText('Orders today');
    });

    test('a failed load says why on every card', async function (assert) {
        this.fetch.failWith = new Error('Nope');
        await render(hbs`<Widget::KpiStrip />`);
        assert.deepEqual(
            findAll('.fleetops-kpi-card-error').map((error) => error.textContent),
            ['Nope', 'Nope', 'Nope', 'Nope', 'Nope']
        );
    });
});
