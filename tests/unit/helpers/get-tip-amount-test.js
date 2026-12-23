import { module, test } from 'qunit';
import { getTipAmount } from '@fleetbase/fleetops-engine/helpers/get-tip-amount';
import formatCurrency from '@fleetbase/ember-ui/utils/format-currency';

module('Unit | Helper | get-tip-amount', function () {
    test('a fixed tip, a percentage of the subtotal, or nothing', function (assert) {
        assert.strictEqual(getTipAmount([500, 10000, 'USD']), formatCurrency(500, 'USD'));
        assert.strictEqual(getTipAmount(['10%', 10000, 'USD']), formatCurrency(1000, 'USD'));
        assert.strictEqual(getTipAmount([undefined, 10000, 'USD']), formatCurrency(0, 'USD'));
    });
});
