import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import { setupIntl } from 'ember-intl/test-support';

module('Integration | Component | widget/kpi-card', function (hooks) {
    setupRenderingTest(hooks);
    setupIntl(hooks, 'en-us');

    test('it waits for the figures, then shows the label, the number and its caption', async function (assert) {
        await render(hbs`<Widget::KpiCard @slug="orders_created" @metrics={{this.metrics}} @title="Orders today" @caption="created since 00:00" />`);
        assert.dom('.fleetops-kpi-card-label').hasText('Orders today');
        assert.dom('.fleetops-kpi-card-value').doesNotExist();

        this.set('metrics', { orders_created: { value: 57 } });
        assert.dom('.fleetops-kpi-card-value').hasText('57');
        assert.dom('.fleetops-kpi-card-caption').hasText('created since 00:00');
        assert.dom('[data-test-kpi-delta]').doesNotExist('no comparison');
        assert.dom('a').doesNotExist('no route, no link');
    });

    test('it shows the change on the period before', async function (assert) {
        this.set('metrics', { orders_created: { value: 57, delta_pct: 12.5 } });
        await render(hbs`<Widget::KpiCard @slug="orders_created" @metrics={{this.metrics}} />`);
        assert.dom('[data-test-kpi-delta]').hasText('+12.5%').hasClass('is-up');

        this.set('metrics', { orders_created: { value: 57, delta_pct: -8 } });
        assert.dom('[data-test-kpi-delta]').hasText('-8%').hasClass('is-down');

        this.set('metrics', { orders_created: { value: 57, delta_pct: 0 } });
        assert.dom('[data-test-kpi-delta]').doesNotExist('no change');
    });

    test('@ofSlug adds the denominator; a tone colours a number that is not zero', async function (assert) {
        this.set('metrics', { stale_gps: { value: 2 }, total_drivers: { value: 5 } });
        await render(hbs`<Widget::KpiCard @slug="stale_gps" @ofSlug="total_drivers" @tone="warn" @metrics={{this.metrics}} />`);
        assert.dom('.fleetops-kpi-card-value').hasText('2 / 5');
        assert.dom('.fleetops-kpi-card').hasClass('is-warn');

        this.set('metrics', {});
        assert.dom('.fleetops-kpi-card-value').hasText('0 / 0', 'missing figures read as zero');
        assert.dom('.fleetops-kpi-card').doesNotHaveClass('is-warn');
    });

    test('a failed load says why', async function (assert) {
        await render(hbs`<Widget::KpiCard @slug="stale_gps" @error="Nope" />`);
        assert.dom('.fleetops-kpi-card-error').hasText('Nope');
    });
});
