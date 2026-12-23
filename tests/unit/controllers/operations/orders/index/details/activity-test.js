import { module, test } from 'qunit';
import { orderChanges } from '@fleetbase/fleetops-engine/controllers/operations/orders/index/details/activity';

module('Unit | Controller | operations/orders/index/details/activity (K1)', function () {
    test('an order’s own tracking statuses become feed changes', function (assert) {
        const at = new Date(2026, 11, 2, 17, 2);
        const order = {
            tracking_number_uuid: 'tn-1',
            tracking_statuses: [
                { tracking_number_uuid: 'tn-1', status: 'Dispatched', details: 'Order has been dispatched.', created_at: at },
                { tracking_number_uuid: 'tn-child', status: 'Started' },
            ],
        };

        assert.deepEqual(orderChanges(order), [{ title: 'Dispatched', detail: 'Order has been dispatched.', at }]);
        assert.strictEqual(orderChanges({ tracking_statuses: [{ status: 'Created' }] }).length, 1, 'without a tracking number, all of them');
        assert.deepEqual(orderChanges(null), []);
    });
});
