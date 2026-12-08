import { module, test } from 'qunit';
import { ORDER_GROUPS, groupOrders, isLate, toneOf } from '@fleetbase/fleetops-engine/utils/active-order-groups';

const now = new Date('2026-12-08T12:00:00Z');
const order = (public_id, status, scheduled_at = null) => ({ public_id, status, scheduled_at });

module('Unit | Utility | active-order-groups', function () {
    test('an order is late once its scheduled time passes before it starts', function (assert) {
        assert.true(isLate(order('a', 'created', '2026-12-08T11:00:00Z'), now));
        assert.false(isLate(order('b', 'started', '2026-12-08T11:00:00Z'), now), 'started orders are not late');
        assert.false(isLate(order('c', 'created', '2026-12-08T13:00:00Z'), now), 'not due yet');
        assert.false(isLate(order('d', 'created'), now), 'never scheduled');
        assert.false(isLate(order('e', 'created', 'not a date'), now));
    });

    test('it groups each order once, splitting unassigned from en route', function (assert) {
        const late = order('late', 'created', '2026-12-08T10:00:00Z');
        const waiting = order('waiting', 'created');
        const driving = order('driving', 'started');
        const grouped = groupOrders([late, waiting], [driving, waiting], now);

        assert.deepEqual(ORDER_GROUPS, ['all', 'late', 'unassigned', 'en_route']);
        assert.deepEqual(
            grouped.all.map((o) => o.public_id),
            ['late', 'waiting', 'driving'],
            'an order in both lists is listed once'
        );
        assert.deepEqual(
            grouped.late.map((o) => o.public_id),
            ['late']
        );
        assert.deepEqual(
            grouped.unassigned.map((o) => o.public_id),
            ['late', 'waiting']
        );
        assert.deepEqual(
            grouped.en_route.map((o) => o.public_id),
            ['driving']
        );
    });

    test('a row is late first, then unassigned or en route', function (assert) {
        const ids = new Set(['waiting', 'late']);

        assert.strictEqual(toneOf(order('late', 'created', '2026-12-08T10:00:00Z'), ids, now), 'late');
        assert.strictEqual(toneOf(order('waiting', 'created'), ids, now), 'unassigned');
        assert.strictEqual(toneOf(order('driving', 'started'), ids, now), 'en_route');
    });
});
