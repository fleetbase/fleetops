import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, settled, click, findAll } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import { setComponentTemplate } from '@ember/component';
import templateOnly from '@ember/component/template-only';
import { setupIntl } from 'ember-intl/test-support';
import Service from '@ember/service';
import { onTimeTone } from '@fleetbase/fleetops-engine/components/widget/top-drivers';
import { periodKey, trendPeriod } from '@fleetbase/fleetops-engine/utils/widget-period';

class StubFetchService extends Service {
    calls = [];
    response = {};
    failWith = null;

    async get(url, params) {
        this.calls.push([url, params]);
        if (this.failWith) {
            throw this.failWith;
        }
        return this.response;
    }
}

module('Integration | Component | widget/order volume and top drivers', function (hooks) {
    setupRenderingTest(hooks);
    setupIntl(hooks, 'en-us');

    hooks.beforeEach(function () {
        this.owner.register('service:fetch', StubFetchService);
        this.owner.register('component:chart', setComponentTemplate(hbs`{{#each @datasets as |dataset|}}<i data-test-dataset>{{dataset.label}}</i>{{/each}}`, templateOnly()));
        this.fetch = this.owner.lookup('service:fetch');
        this.periods = () => this.fetch.calls.map(([, params]) => params.period);
    });

    test('windows: a trend has no single day, and an unknown period is named today', function (assert) {
        assert.strictEqual(trendPeriod(undefined, '14d'), '14d');
        assert.strictEqual(trendPeriod('today', '14d'), '7d');
        assert.strictEqual(trendPeriod('30d', '14d'), '30d');
        assert.strictEqual(periodKey('7d'), 'week');
        assert.strictEqual(periodKey('90d'), 'today');
    });

    module('order volume', function (hooks) {
        hooks.beforeEach(function () {
            this.fetch.response = {
                labels: ['Dec 14', 'Dec 15'],
                datasets: [
                    { label: 'Completed', data: [0, 0] },
                    { label: 'Created', data: [20, 39] },
                    { label: 'Dispatched', data: [1, 0] },
                ],
            };
        });

        test('it follows the dashboard period and draws only the statuses there are', async function (assert) {
            this.set('period', 'today');
            await render(hbs`<Widget::OrdersByStatus @metricPeriod={{this.period}} />`);

            assert.dom('[data-test-order-volume-total]').hasText('60 orders in 7 days');
            assert.deepEqual(
                findAll('[data-test-dataset]').map((dataset) => dataset.textContent),
                ['Created', 'Dispatched']
            );
            assert.dom('button').doesNotExist('the dashboard toggle is the switch');

            this.set('period', '30d');
            await settled();
            assert.deepEqual(this.periods(), ['7d', '30d']);
        });

        test('without a dashboard period it has its own switch', async function (assert) {
            await render(hbs`<Widget::OrdersByStatus />`);
            assert.dom('button[aria-pressed="true"]').hasText('14d');

            await click('button:last-of-type');
            assert.dom('button[aria-pressed="true"]').hasText('30d');
            assert.deepEqual(this.periods(), ['14d', '30d']);
        });

        test('it says when there were no orders, and why a load failed', async function (assert) {
            this.fetch.response = {};
            await render(hbs`<Widget::OrdersByStatus @metricPeriod="7d" />`);
            assert.dom('[data-test-order-volume-empty]').containsText('No orders in the last 7 days.');

            this.fetch.failWith = new Error('offline');
            await render(hbs`<Widget::OrdersByStatus @metricPeriod="7d" />`);
            assert.dom('[role="alert"]').hasText('offline');
        });
    });

    module('top drivers', function () {
        test('it ranks the drivers of the period, by the chosen measure', async function (assert) {
            this.fetch.response = {
                rows: [
                    { name: 'Mira', orders_completed: 1, distance_m: 1000, on_time_pct: 0 },
                    { name: 'Shiv', orders_completed: 9, distance_m: 0, on_time_pct: null },
                ],
            };
            this.set('period', '7d');
            await render(hbs`<Widget::TopDrivers @metricPeriod={{this.period}} />`);

            const rows = findAll('[data-test-top-driver]');
            assert.dom(rows[0]).includesText('Mira').includesText('1 order ·');
            assert.dom(rows[0].querySelector('.fleetops-driver-on-time')).hasText('0%', 'never on time is a figure');
            assert.dom(rows[1].querySelector('.fleetops-driver-on-time')).doesNotExist('nothing to be late for is not');

            await click('[data-test-top-drivers-sort="distance"]');
            assert.dom('[data-test-top-drivers-sort="distance"]').hasAttribute('aria-pressed', 'true');
            this.set('period', '30d');
            await settled();
            assert.deepEqual(
                this.fetch.calls.map(([, params]) => [params.period, params.sort_by]),
                [
                    ['7d', 'orders_completed'],
                    ['7d', 'distance'],
                    ['30d', 'distance'],
                ]
            );
        });

        test('with no completed orders it says so; a failure says why', async function (assert) {
            await render(hbs`<Widget::TopDrivers />`);
            assert.dom('[data-test-top-drivers-empty]').hasText('No completed orders in this period.');
            assert.deepEqual(this.periods(), ['30d'], 'without a dashboard period, the last 30 days');

            this.fetch.failWith = new Error('offline');
            await render(hbs`<Widget::TopDrivers />`);
            assert.dom('[role="alert"]').hasText('offline');
        });

        test('on time is good from 95%, fair from 85%', function (assert) {
            assert.deepEqual([95, 85, 84].map(onTimeTone), ['good', 'fair', 'poor']);
        });
    });
});
