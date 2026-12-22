import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import Service from '@ember/service';

class HostRouterStub extends Service {}

module('Unit | Controller | management/fuel-transactions/index/details', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:host-router', HostRouterStub);
    });

    test('the sheet leads with amount, quantity and odometer', function (assert) {
        const controller = this.owner.lookup('controller:management/fuel-transactions/index/details');
        controller.model = { amount: 245, volume: 62.5, metric_unit: 'L', currency: 'SAR', odometer: 120440, plate_number: 'ABC 4821' };

        const [amount, quantity, odometer] = controller.stats;
        assert.strictEqual(amount.label, 'Amount');
        assert.true(amount.value.includes('245'));
        assert.strictEqual(quantity.value, '62.5 L');
        assert.true(quantity.help.endsWith('/L'), 'with the price per unit');
        assert.strictEqual(odometer.value, '120440');
        assert.strictEqual(odometer.help, 'ABC 4821');
    });

    test('missing figures show a dash, and no price per unit without a quantity', function (assert) {
        const controller = this.owner.lookup('controller:management/fuel-transactions/index/details');
        controller.model = { amount: 10, volume: 0 };

        const [amount, quantity, odometer] = controller.stats;
        assert.strictEqual(amount.help, '', 'no station');
        assert.strictEqual(quantity.help, '');
        assert.strictEqual(odometer.value, '—');
        controller.model = null;
        assert.deepEqual(
            controller.stats.map((stat) => stat.value),
            ['—', '—', '—']
        );
    });

    test('its header button reprocesses the purchase', function (assert) {
        const controller = this.owner.lookup('controller:management/fuel-transactions/index/details');
        const modes = [];
        controller.confirmAction = (mode) => modes.push(mode);

        controller.actionButtons[0].onClick();
        assert.deepEqual(modes, ['reprocess']);
    });
});
