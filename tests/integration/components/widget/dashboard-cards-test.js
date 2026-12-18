import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, settled, findAll } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import { setupIntl } from 'ember-intl/test-support';
import Service from '@ember/service';
import EmberRouter from '@ember/routing/router';
import { time } from '@fleetbase/fleetops-engine/components/widget/todays-schedule';
import { dotColor, when } from '@fleetbase/fleetops-engine/components/widget/activity-feed';
import { age } from '@fleetbase/fleetops-engine/components/widget/needs-attention';

class DashboardCardsTestRouter extends EmberRouter {
    location = 'none';
    rootURL = '/';
    static dslCallbacks = [];
}

// Dashboard widgets use the host router, where the engine is mounted under console.fleet-ops.
DashboardCardsTestRouter.map(function () {
    this.route('console', { path: '/' }, function () {
        this.route('fleet-ops', function () {
            this.route('operations', { path: '/' }, function () {
                this.route('scheduler', function () {});
                this.route('orders', { path: '/' }, function () {});
            });
        });
    });
});

class StubFetchService extends Service {
    calls = [];
    responses = {};
    failWith = null;

    async get(url, params) {
        this.calls.push([url, params]);
        if (this.failWith) {
            throw this.failWith;
        }
        return this.responses[url];
    }
}

module('Integration | Component | widget/dashboard cards (S2)', function (hooks) {
    setupRenderingTest(hooks);
    setupIntl(hooks, 'en-us');

    hooks.beforeEach(function () {
        this.owner.register('router:main', DashboardCardsTestRouter);
        this.owner.setupRouter();
        this.owner.register('service:fetch', StubFetchService);
        this.fetch = this.owner.lookup('service:fetch');
    });

    module('needs attention', function () {
        test('it lists quiet drivers, orders without a driver and orders without a slot, each with its action', async function (assert) {
            this.fetch.responses['fleet-ops/analytics/dashboard-attention'] = {
                count: 4,
                items: [
                    { type: 'stale_gps', driver: 'Mira Rahman', phone: '+6590000000', order: 'FLE4241838421SG', minutes: 10 },
                    { type: 'stale_gps', driver: 'Shiv Thakker', phone: null, order: null, minutes: 6 },
                    { type: 'unassigned', count: 2, orders: ['FLE4869018718SG', 'FLE4709470213SG'] },
                    { type: 'unscheduled', count: 3 },
                    { type: 'something_new' },
                ],
            };
            await render(hbs`<Widget::NeedsAttention />`);

            assert.dom('[data-test-needs-attention-count]').hasText('4');
            const rows = findAll('[data-test-attention-row]');
            assert.deepEqual(
                rows.map((row) => row.dataset.testAttentionRow),
                ['stale_gps', 'stale_gps', 'unassigned', 'unscheduled'],
                'unknown kinds are left out'
            );
            assert.dom(rows[0]).includesText('FLE4241838421SG');
            assert.dom(rows[0]).includesText('Mira Rahman · no GPS for 10 min');
            assert.dom(rows[0].querySelector('[data-test-attention-action]')).hasAttribute('href', 'tel:+6590000000');
            assert.dom(rows[1]).includesText('Shiv Thakker', 'no order: the driver is the title').includesText('No GPS for 6 min', 'and is not named twice');
            assert.dom(rows[1].querySelector('[data-test-attention-action]')).doesNotExist('no phone, no Call');
            assert.dom(rows[2]).includesText('2 orders without a driver');
            assert.dom(rows[2]).includesText('FLE4869018718SG, FLE4709470213SG');
            assert.dom(rows[2].querySelector('[data-test-attention-action]')).hasText('Assign');
            assert.dom(rows[3]).includesText('3 unscheduled orders');
            assert.dom(rows[3].querySelector('[data-test-attention-action]')).hasText('Schedule');
            assert.deepEqual(this.fetch.calls, [['fleet-ops/analytics/dashboard-attention', {}]], 'live: no period');
        });

        test('a long silence is told in hours, then days', function (assert) {
            assert.deepEqual(age(59), { unit: 'minutes', count: 59 });
            assert.deepEqual(age(60), { unit: 'hours', count: 1 });
            assert.deepEqual(age(47 * 60 + 59), { unit: 'hours', count: 47 });
            assert.deepEqual(age(24677), { unit: 'days', count: 17 });
        });

        test('with nothing to do it says so; a failure says why', async function (assert) {
            this.fetch.responses['fleet-ops/analytics/dashboard-attention'] = {};
            await render(hbs`<Widget::NeedsAttention />`);
            assert.dom('[data-test-attention-empty]').hasText('Nothing needs you right now.');
            assert.dom('[data-test-needs-attention-count]').doesNotExist();

            this.fetch.failWith = new Error('offline');
            await render(hbs`<Widget::NeedsAttention />`);
            assert.dom('[role="alert"]').hasText('offline');

            this.fetch.failWith = {};
            await render(hbs`<Widget::NeedsAttention />`);
            assert.dom('[role="alert"]').hasText('Failed to load');
        });
    });

    module('orders by status', function () {
        test('it draws the bars and follows the dashboard period', async function (assert) {
            this.fetch.responses['fleet-ops/analytics/dashboard-status'] = {
                total: 57,
                bars: [
                    { key: 'created', count: 18, percent: 95 },
                    { key: 'completed', count: 19, percent: 100 },
                    { key: 'mystery', count: 1, percent: null },
                ],
            };
            this.set('period', undefined);
            await render(hbs`<Widget::StatusBars @metricPeriod={{this.period}} />`);

            assert.dom('[data-test-status-bars-total]').hasText('57 today');
            assert.dom('[data-test-status-bar="created"]').includesText('Created');
            assert.dom('[data-test-status-bar="created"]').includesText('18');
            assert.dom('[data-test-status-bar="created"] .fleetops-status-bar-fill').hasAttribute('style', 'width: 95%; background-color: #60A5FA');
            assert.dom('[data-test-status-bar="mystery"] .fleetops-status-bar-fill').hasAttribute('style', 'width: 0%; background-color: #94A3B8');
            assert.deepEqual(this.fetch.calls[0], ['fleet-ops/analytics/dashboard-status', { period: 'today' }]);

            this.set('period', '7d');
            await settled();
            assert.deepEqual(this.fetch.calls[1], ['fleet-ops/analytics/dashboard-status', { period: '7d' }]);
            assert.dom('[data-test-status-bars-total]').hasText('57 this week');

            this.set('period', '30d');
            await settled();
            assert.dom('[data-test-status-bars-total]').hasText('57 this month');
        });

        test('an empty answer reads as nothing', async function (assert) {
            this.fetch.responses['fleet-ops/analytics/dashboard-status'] = {};
            await render(hbs`<Widget::StatusBars />`);

            assert.dom('[data-test-status-bars-total]').hasText('0 today');
            assert.dom('[data-test-status-bar]').doesNotExist();
        });
    });

    module("today's schedule", function () {
        test('it lists the next orders with their time, driver and route', async function (assert) {
            const at = new Date(2026, 6, 20, 22, 30).toISOString();
            this.fetch.responses['fleet-ops/analytics/dashboard-schedule'] = {
                unscheduled: 3,
                items: [
                    { id: 'FLE6909140245SG', label: 'FLE-LABEL', scheduled_at: at, driver: 'Shiv Thakker', route: 'Mandai → MT Gym' },
                    { id: 'FLE4941759867SG', scheduled_at: at, driver: null, route: null },
                ],
            };
            await render(hbs`<Widget::TodaysSchedule />`);

            assert.dom('[data-test-schedule-unscheduled]').hasText('3 unscheduled');
            assert.dom('[data-test-schedule-row="FLE6909140245SG"]').includesText('22:30');
            assert.dom('[data-test-schedule-row="FLE6909140245SG"]').includesText('Shiv Thakker');
            assert.dom('[data-test-schedule-row="FLE6909140245SG"]').includesText('FLE-LABEL · Mandai → MT Gym');
            assert.dom('[data-test-schedule-row="FLE4941759867SG"]').includesText('No driver yet');
        });

        test('with nothing scheduled it says so', async function (assert) {
            this.fetch.responses['fleet-ops/analytics/dashboard-schedule'] = {};
            await render(hbs`<Widget::TodaysSchedule />`);

            assert.dom('[data-test-schedule-empty]').exists();
            assert.dom('[data-test-schedule-unscheduled]').doesNotExist();
        });

        test('times are HH:mm, and nothing for a bad date', function (assert) {
            assert.strictEqual(time(new Date(2026, 0, 1, 7, 5).toISOString()), '07:05');
            assert.strictEqual(time('not a date'), '');
        });
    });

    module('activity', function () {
        test('it lists the latest changes with a coloured dot and the time', async function (assert) {
            this.fetch.responses['fleet-ops/analytics/dashboard-activity'] = {
                items: [
                    {
                        code: 'COMPLETED',
                        status: 'Order completed',
                        details: 'Delivered with photo proof',
                        tracking: 'FLE5203318874SG',
                        created_at: new Date(2026, 6, 20, 17, 31).toISOString(),
                    },
                    { code: 'CREATED', status: 'Order created', details: null, tracking: null, created_at: null },
                ],
            };
            await render(hbs`<Widget::ActivityFeed />`);

            const rows = findAll('[data-test-activity-row]');
            assert.dom(rows[0]).includesText('FLE5203318874SG · Delivered with photo proof');
            assert.dom(rows[0]).includesText('17:31');
            assert.dom(rows[0].querySelector('.fleetops-activity-dot')).hasAttribute('style', 'background-color: #22C55E');
            assert.dom(rows[1]).includesText('Order created', 'the status stands in for missing details');
        });

        test("today's changes show the time, older ones the date too", function (assert) {
            const now = new Date();
            assert.strictEqual(when(now.toISOString()), time(now.toISOString()));

            const older = when(new Date(now.getFullYear(), now.getMonth(), now.getDate() - 40, 17, 31).toISOString());
            assert.ok(/^.+, 17:31$/.test(older), older);
            assert.strictEqual(when(null), '');
        });

        test('with no activity it says so', async function (assert) {
            this.fetch.responses['fleet-ops/analytics/dashboard-activity'] = {};
            await render(hbs`<Widget::ActivityFeed />`);

            assert.dom('[data-test-activity-empty]').hasText('No activity yet.');
        });

        test('dots are green when done, amber on trouble, blue otherwise', function (assert) {
            assert.strictEqual(dotColor('delivered'), '#22C55E');
            assert.strictEqual(dotColor('ORDER_CANCELED'), '#F59E0B');
            assert.strictEqual(dotColor('DISPATCHED'), '#60A5FA');
            assert.strictEqual(dotColor(undefined), '#60A5FA');
        });
    });
});
