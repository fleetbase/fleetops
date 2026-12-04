import { module, test } from 'qunit';
import { DETAILS_ROUTES, panelUrlResolver } from '@fleetbase/fleetops-engine/utils/panel-urls';
import { initialize } from '@fleetbase/fleetops-engine/instance-initializers/register-panel-urls';

module('Unit | Utility | panel-urls', function () {
    const driver = { id: 'd1', constructor: { modelName: 'driver' } };

    test('every details route is inside the engine', function (assert) {
        assert.strictEqual(DETAILS_ROUTES.driver, 'management.drivers.index.details');
        assert.strictEqual(DETAILS_ROUTES.vehicle, 'management.vehicles.index.details');
        assert.strictEqual(DETAILS_ROUTES.order, 'operations.orders.index.details');
    });

    test('the resolver builds the details URL under the mount point', function (assert) {
        const calls = [];
        const router = {
            urlFor(name, record) {
                calls.push([name, record]);
                return `/fleet-ops/x/${record.id}`;
            },
        };
        const resolve = panelUrlResolver(router, 'console.fleet-ops');

        assert.strictEqual(resolve({}, driver), '/fleet-ops/x/d1');
        assert.deepEqual(calls, [['console.fleet-ops.management.drivers.index.details', driver]]);
        assert.strictEqual(resolve({}, { _internalModel: { modelName: 'vehicle' }, id: 'v' }), '/fleet-ops/x/v', 'older records name their model on _internalModel');
    });

    test('records without a page, or a router that cannot answer, give null', function (assert) {
        const resolve = panelUrlResolver({ urlFor: () => '/x' }, 'console.fleet-ops');
        assert.strictEqual(resolve({}, { constructor: { modelName: 'zone' } }), null);
        assert.strictEqual(resolve({}, null), null);
        assert.strictEqual(panelUrlResolver(null, 'console.fleet-ops')({}, driver), null);

        const throwing = panelUrlResolver(
            {
                urlFor() {
                    throw new Error('no route');
                },
            },
            'console.fleet-ops'
        );
        assert.strictEqual(throwing({}, driver), null);
    });

    test('the instance initializer registers the resolver when the host can take it', function (assert) {
        const added = [];
        const router = { urlFor: (name) => `/${name}` };
        const services = {
            'service:resource-context-panel': { addUrlResolver: (resolver) => added.push(resolver) },
            'service:host-router': router,
        };
        initialize({ mountPoint: 'console.ops', lookup: (name) => services[name] ?? null });
        assert.strictEqual(added.length, 1);
        assert.strictEqual(added[0]({}, driver), '/console.ops.management.drivers.index.details');

        initialize({ lookup: (name) => (name === 'service:router' ? router : name === 'service:resource-context-panel' ? services[name] : null) });
        assert.strictEqual(added[1]({}, driver), '/console.fleet-ops.management.drivers.index.details', 'falls back to the router and the default mount point');

        initialize({ lookup: () => ({}) });
        initialize({
            lookup() {
                throw new Error('no owner');
            },
        });
        assert.strictEqual(added.length, 2, 'an older host or a broken lookup registers nothing');
    });
});
