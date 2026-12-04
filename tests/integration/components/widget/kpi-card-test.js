import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, settled } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import Service from '@ember/service';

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

module('Integration | Component | widget/kpi-card', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:fetch', StubFetchService);
        this.fetch = this.owner.lookup('service:fetch');
    });

    test('it shows the label, the number and its caption, and asks for the period', async function (assert) {
        this.fetch.responses['fleet-ops/metrics/orders_created'] = { value: 57 };
        this.set('period', 'today');
        await render(hbs`<Widget::KpiCard @slug="orders_created" @period={{this.period}} @title="Orders today" @caption="created since 00:00" />`);

        assert.dom('.fleetops-kpi-card-label').hasText('Orders today');
        assert.dom('.fleetops-kpi-card-value').hasText('57');
        assert.dom('.fleetops-kpi-card-caption').hasText('created since 00:00');
        assert.deepEqual(this.fetch.calls, [['fleet-ops/metrics/orders_created', { compare: false, period: 'today' }]]);

        this.set('period', '7d');
        await settled();
        assert.deepEqual(this.fetch.calls[1], ['fleet-ops/metrics/orders_created', { compare: false, period: '7d' }], 'a new period reloads');
    });

    test('a live count sends no period; @ofSlug adds the denominator; a tone colours it', async function (assert) {
        this.fetch.responses['fleet-ops/metrics/drivers_online'] = { value: 2 };
        this.fetch.responses['fleet-ops/metrics/total_drivers'] = { value: 5 };
        await render(hbs`<Widget::KpiCard @slug="drivers_online" @ofSlug="total_drivers" @tone="warn" @title="Drivers online" />`);

        assert.dom('.fleetops-kpi-card-value').hasText('2 / 5');
        assert.dom('.fleetops-kpi-card').hasClass('is-warn');
        assert.dom('.fleetops-kpi-card-caption').doesNotExist();
        assert.deepEqual(
            this.fetch.calls.map(([, params]) => params),
            [{ compare: false }, { compare: false }]
        );
    });

    test('a missing value reads as zero, and a missing total as zero', async function (assert) {
        this.fetch.responses['fleet-ops/metrics/total_drivers'] = {};
        await render(hbs`<Widget::KpiCard @slug="stale_gps" @ofSlug="total_drivers" />`);

        assert.dom('.fleetops-kpi-card-value').hasText('0 / 0');
        assert.dom('.fleetops-kpi-card').doesNotHaveClass('is-warn');
    });

    test('a failed load says why', async function (assert) {
        this.fetch.failWith = new Error('Nope');
        await render(hbs`<Widget::KpiCard @slug="stale_gps" />`);
        assert.dom('.fleetops-kpi-card-error').hasText('Nope');

        this.fetch.failWith = {};
        await render(hbs`<Widget::KpiCard @slug="stale_gps" />`);
        assert.dom('.fleetops-kpi-card-error').hasText('Failed to load metric');
    });
});
