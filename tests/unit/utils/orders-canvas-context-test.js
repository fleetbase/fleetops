import { module, test } from 'qunit';
import { ORDERS_INDEX_ROUTE, isActiveOrder, isLocationStale, orderDetailsChips, orderDetailsCrumbs, ordersChips, ordersCrumbs } from '@fleetbase/fleetops-engine/utils/orders-canvas-context';

const stale = { tracker_data: { insights: { is_location_stale: true } } };

module('Unit | Utility | orders-canvas-context', function () {
    test('isActiveOrder and isLocationStale', function (assert) {
        assert.true(isActiveOrder({ status: 'dispatched' }));
        assert.true(isActiveOrder({ status: 'Started' }));
        assert.false(isActiveOrder({ status: 'created' }));
        assert.false(isActiveOrder({ status: 'completed' }));
        assert.false(isActiveOrder({ status: 'canceled' }));
        assert.false(isActiveOrder({}));
        assert.false(isActiveOrder(null));
        assert.true(isLocationStale(stale));
        assert.false(isLocationStale({ tracker_data: { insights: { is_location_stale: 'yes' } } }));
        assert.false(isLocationStale(null));
    });

    test('ordersChips counts active orders and stale GPS', function (assert) {
        const orders = [{ status: 'dispatched', ...stale }, { status: 'started' }, { status: 'created', ...stale }, { status: 'completed' }];

        assert.deepEqual(ordersChips(orders), [
            { label: '2 active', tone: 'info' },
            { label: '2 stale GPS', tone: 'warn' },
        ]);
        assert.deepEqual(ordersChips([{ status: 'started' }]), [{ label: '1 active', tone: 'info' }], 'no stale chip without stale orders');
        assert.deepEqual(ordersChips(null), [{ label: '0 active', tone: 'info' }], 'no orders');
        assert.deepEqual(ordersChips({ toArray: () => [{ status: 'started' }] }), [{ label: '1 active', tone: 'info' }], 'record array');
        assert.deepEqual(ordersChips(new Set([{ status: 'started' }])), [{ label: '1 active', tone: 'info' }], 'iterable');
        assert.deepEqual(ordersChips({}), [{ label: '0 active', tone: 'info' }], 'not a list');
    });

    test('crumbs lead from Fleet-Ops to the orders index', function (assert) {
        assert.deepEqual(ordersCrumbs('Orders', 'Map'), [
            { label: 'Fleet-Ops', route: 'console.fleet-ops' },
            { label: 'Orders', route: ORDERS_INDEX_ROUTE },
            { label: 'Map', tabTitle: 'Orders · Map' },
        ]);
        assert.strictEqual(ordersCrumbs('Orders').length, 2, 'no view crumb without a view');
        assert.deepEqual(orderDetailsCrumbs('Orders', { tracking: 'FLE8980852752SG', public_id: 'order_abc' }).at(-1), { label: 'FLE8980852752SG' }, 'the tracking number reads best');
        assert.deepEqual(orderDetailsCrumbs('Orders', { tracking: '', public_id: 'order_abc' }).at(-1), { label: 'order_abc' });
        assert.deepEqual(orderDetailsCrumbs('Orders', { id: 7 }).at(-1), { label: '7' });
        assert.strictEqual(orderDetailsCrumbs('Orders', null).length, 2, 'no record crumb without an order');
    });

    test('orderDetailsChips shows the status and stale GPS', function (assert) {
        assert.deepEqual(orderDetailsChips({ status: 'driver_enroute', ...stale }), [
            { label: 'Driver Enroute', tone: 'info' },
            { label: 'Stale GPS', tone: 'warn' },
        ]);
        assert.deepEqual(orderDetailsChips({ status: 'completed' }), [{ label: 'Completed', tone: 'ok' }]);
        assert.deepEqual(orderDetailsChips(null), []);
    });
});
