import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import Service from '@ember/service';
import { ORDERS_INDEX_ROUTE } from '@fleetbase/fleetops-engine/utils/orders-canvas-context';

module('Unit | Route | operations/orders/index (canvas shell)', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register(
            'service:order-socket-events',
            class extends Service {
                startCompany() {}
            }
        );
        this.calls = [];
        const controller = this.owner.lookup('controller:operations/orders/index');
        controller.syncCanvas = () => this.calls.push('sync');
        controller.releaseCanvas = () => this.calls.push('release');
        this.controller = controller;
    });

    test('the index syncs the canvas on setup and releases it on exit', function (assert) {
        const route = this.owner.lookup('route:operations/orders/index');

        route.setupController(this.controller, []);
        route.deactivate();

        assert.deepEqual(this.calls, ['sync', 'release']);
    });

    test('order details hand the context back only when returning to the index', function (assert) {
        const route = this.owner.lookup('route:operations/orders/index/details');

        route.deactivate({ to: { name: 'console.fleet-ops.management.drivers.index' } });
        assert.deepEqual(this.calls, [], 'leaving the orders pages');

        route.deactivate({ to: { name: ORDERS_INDEX_ROUTE } });
        assert.deepEqual(this.calls, ['sync'], 'back on the index');

        route.deactivate();
        assert.deepEqual(this.calls, ['sync'], 'no transition');
    });
});
