import { module, test } from 'qunit';
import { isNewActivity } from '@fleetbase/fleetops-engine/components/order/details-view';

module('Unit | Component | order/details-view', function () {
    test('it loads again when the order moves on, not when its history arrives', function (assert) {
        const opened = { id: 'a', status: 'created', history: 0 };
        assert.false(isNewActivity(opened, { ...opened, history: 2 }), 'the history it opened without');
        assert.false(isNewActivity(opened, { ...opened }));

        const loaded = { id: 'a', status: 'created', history: 2 };
        assert.true(isNewActivity(loaded, { ...loaded, history: 3 }), 'an activity update');
        assert.true(isNewActivity(loaded, { ...loaded, status: 'dispatched' }), 'a new status');
        assert.true(isNewActivity(opened, { ...opened, status: 'dispatched', history: 2 }), 'the list had an old status');
        assert.true(isNewActivity(loaded, { id: 'b', status: 'created', history: 2 }), 'another order');
    });
});
