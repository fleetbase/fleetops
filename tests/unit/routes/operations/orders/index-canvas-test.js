import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import Service from '@ember/service';
import OrdersIndexController from '@fleetbase/fleetops-engine/controllers/operations/orders/index';
import OrdersIndexRoute from '@fleetbase/fleetops-engine/routes/operations/orders/index';
import { ORDERS_INDEX_ROUTE } from '@fleetbase/fleetops-engine/utils/orders-canvas-context';

module('Unit | Route | operations/orders/index (canvas shell)', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        // The dummy app has no app/ re-exports for the orders index controller and route.
        const calls = [];
        this.calls = calls;
        this.owner.register(
            'controller:operations/orders/index',
            class extends OrdersIndexController {
                syncCanvas() {
                    calls.push('sync');
                }
                releaseCanvas() {
                    calls.push('release');
                }
            }
        );
        this.owner.register('route:operations/orders/index', OrdersIndexRoute);
        // The engine host provides this; the dummy app does not.
        this.owner.register('service:hostRouter', class extends Service {});
        this.owner.register(
            'service:order-socket-events',
            class extends Service {
                startCompany() {
                    calls.push('startCompany');
                }
            }
        );
        this.controller = this.owner.lookup('controller:operations/orders/index');
    });

    test('the index syncs the canvas on setup and releases it on exit', function (assert) {
        const route = this.owner.lookup('route:operations/orders/index');
        assert.deepEqual(this.calls, [], 'building the controller does not subscribe to order events');

        route.setupController(this.controller, []);
        route.deactivate();

        assert.deepEqual(this.calls, ['sync', 'startCompany', 'release'], 'the company order events start once the page is set up');
    });

    test('order details hand the context back only when returning to the index', function (assert) {
        const route = this.owner.lookup('route:operations/orders/index/details');

        route.deactivate({ to: { name: 'console.fleet-ops.management.drivers.index' } });
        assert.deepEqual(this.calls, [], 'leaving the orders pages');

        route.deactivate({ to: { name: ORDERS_INDEX_ROUTE } });
        assert.deepEqual(this.calls, ['sync'], 'back on the index');

        route.deactivate({ to: { name: `${ORDERS_INDEX_ROUTE}.index` } });
        assert.deepEqual(this.calls, ['sync', 'sync'], 'closing the sheet lands on the index leaf');

        route.deactivate();
        assert.deepEqual(this.calls, ['sync', 'sync'], 'no transition');
    });
});
