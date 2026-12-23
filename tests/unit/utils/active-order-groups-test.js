import { module, test } from 'qunit';
import { ORDER_GROUPS, driverNameOf, groupOrders, hasDriver, isLate, isOpen, toneOf } from '@fleetbase/fleetops-engine/utils/active-order-groups';

const now = new Date('2026-12-08T12:00:00Z');
const order = (public_id, status, extra = {}) => ({ public_id, status, scheduled_at: null, ...extra });

module('Unit | Utility | active-order-groups', function () {
    test('an order is open until it is finished, whatever its order type calls its steps', function (assert) {
        ['created', 'dispatched', 'started', 'driver_enroute', 'at_customs'].forEach((status) => assert.true(isOpen({ status }), status));
        ['completed', 'canceled', 'order_canceled', 'expired', 'returned'].forEach((status) => assert.false(isOpen({ status }), status));
        assert.false(isOpen({}), 'a record that is not loaded yet');
        assert.false(isOpen(null));
    });

    test('an order is late once its scheduled time passes before it starts', function (assert) {
        assert.true(isLate(order('a', 'created', { scheduled_at: '2026-12-08T11:00:00Z' }), now));
        assert.false(isLate(order('b', 'started', { scheduled_at: '2026-12-08T11:00:00Z' }), now), 'started orders are not late');
        assert.false(isLate(order('c', 'created', { scheduled_at: '2026-12-08T13:00:00Z' }), now), 'not due yet');
        assert.false(isLate(order('d', 'created'), now), 'never scheduled');
        assert.false(isLate(order('e', 'created', { scheduled_at: 'not a date' }), now));
    });

    test('an order has a driver by any field that says so', function (assert) {
        assert.false(hasDriver(order('a', 'created')));
        assert.true(hasDriver(order('b', 'started', { driver_assigned: { id: 'd1', name: 'Ana Lim' } })));
        assert.true(hasDriver(order('c', 'started', { driver_assigned_uuid: 'uuid' })));
        assert.true(hasDriver(order('d', 'started', { has_driver_assigned: true })));
        assert.true(hasDriver(order('e', 'started', { driver_name: 'Ben Tan' })));

        assert.strictEqual(driverNameOf(order('b', 'started', { driver_assigned: { id: 'd1', name: 'Ana Lim' } })), 'Ana Lim');
        assert.strictEqual(driverNameOf(order('e', 'started', { driver_name: 'Ben Tan' })), 'Ben Tan');
        assert.strictEqual(driverNameOf(order('a', 'created')), null);
    });

    test('it groups each order once by whether it has a driver, leaving finished ones out', function (assert) {
        const late = order('late', 'created', { scheduled_at: '2026-12-08T10:00:00Z' });
        const waiting = order('waiting', 'created');
        const driving = order('driving', 'started', { driver_assigned: { id: 'd1', name: 'Ana Lim' } });
        // Listed as unassigned, but the record says otherwise.
        const accepted = order('accepted', 'accepted', { has_driver_assigned: true });
        const done = order('done', 'completed');
        const grouped = groupOrders([late, waiting, accepted, done], [driving, waiting], now);

        assert.deepEqual(ORDER_GROUPS, ['all', 'late', 'unassigned', 'en_route']);
        assert.deepEqual(
            grouped.all.map((o) => o.public_id),
            ['late', 'waiting', 'accepted', 'driving'],
            'each order once, without the finished one'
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
            ['accepted', 'driving']
        );
    });

    test('a row is late first, then unassigned or en route', function (assert) {
        assert.strictEqual(toneOf(order('late', 'created', { scheduled_at: '2026-12-08T10:00:00Z' }), now), 'late');
        assert.strictEqual(toneOf(order('waiting', 'created'), now), 'unassigned');
        assert.strictEqual(toneOf(order('driving', 'started', { driver_name: 'Ana Lim' }), now), 'en_route');
    });
});
