import { module, test } from 'qunit';
import { priorityOf, priorityStep } from '@fleetbase/fleetops-engine/utils/order-priority';

module('Unit | Utility | order-priority', function () {
    test('nothing set is normal; the rest stays within the scale', function (assert) {
        assert.deepEqual([null, undefined, '', 'x', 0, '75', -5, 180].map(priorityOf), [50, 50, 50, 50, 0, 75, 0, 100]);
    });

    test('a value is named after the nearest step', function (assert) {
        assert.deepEqual(
            [0, 10, 15, 50, 85, 90].map((value) => priorityStep(value).label),
            ['Lowest', 'Lowest', 'Low', 'Normal', 'High', 'Urgent']
        );
    });
});
