import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import Service from '@ember/service';
import { isOrderIdentifier } from '@fleetbase/fleetops-engine/routes/operations/orders/index/details';

module('Unit | Route | operations/orders/index/details', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        // The engine host provides this; the dummy app does not.
        if (!this.owner.hasRegistration('service:hostRouter')) {
            this.owner.register('service:hostRouter', class extends Service {});
        }
    });

    test('it exists', function (assert) {
        let route = this.owner.lookup('route:operations/orders/index/details');
        assert.ok(route);
    });

    test('an extension’s page opened by its URL goes to that page, not to an order of that name', function (assert) {
        const route = this.owner.lookup('route:operations/orders/index/details');
        const went = [];
        route.hostRouter = { replaceWith: (...args) => went.push(args) };
        route.menuService = { lookupMenuItem: (registry, slug, view, section) => (section === 'settings' && slug === 'loconav' ? { slug } : undefined) };
        const at = (public_id, slug) => ({ to: { params: { slug }, queryParams: { view: 'loco-nav' }, parent: { params: { public_id } } } });

        route.beforeModel(at('settings', 'loconav'));
        assert.deepEqual(went, [['console.fleet-ops.virtual', 'settings', 'loconav', { queryParams: { view: 'loco-nav' } }]]);
        assert.strictEqual(route.extensionPageAt(at('order_x1', 'loconav')), null, 'an order’s own page');
        assert.strictEqual(route.extensionPageAt(at('settings', 'unknown')), null);
    });

    test('willTransition does not cleanup when switching inside order details tabs', function (assert) {
        const route = this.owner.lookup('route:operations/orders/index/details');
        const calls = [];
        route.controllerFor = () => ({
            teardownRealtime: () => calls.push('teardownRealtime'),
            teardownRoutingControls: () => calls.push('teardownRoutingControls'),
        });

        assert.true(
            route.willTransition({
                from: { name: 'console.fleet-ops.operations.orders.index.details.virtual' },
                to: { name: 'console.fleet-ops.operations.orders.index.details.index' },
            })
        );
        route.willTransition({
            from: { name: 'console.fleet-ops.operations.orders.index.details.index' },
            to: { name: 'console.fleet-ops.operations.orders.index.details.index' },
        });

        assert.deepEqual(calls, []);
    });

    test('willTransition cleans up when leaving the order details route tree', function (assert) {
        const route = this.owner.lookup('route:operations/orders/index/details');
        const calls = [];
        route.controllerFor = (name) => {
            calls.push(`controllerFor ${name}`);
            return {
                teardownRealtime: () => calls.push('teardownRealtime'),
                teardownRoutingControls: () => calls.push('teardownRoutingControls'),
            };
        };

        assert.true(
            route.willTransition({
                from: { name: 'console.fleet-ops.operations.orders.index.details.index' },
                to: { name: 'console.fleet-ops.operations.orders.index' },
            })
        );

        assert.deepEqual(calls, ['controllerFor operations.orders.index.details', 'teardownRealtime', 'teardownRoutingControls']);
    });

    test('isOrderIdentifier accepts an order public_id or a UUID only', function (assert) {
        assert.true(isOrderIdentifier('order_abc123'));
        assert.true(isOrderIdentifier('order_A-b_9'));
        assert.true(isOrderIdentifier('3f2504e0-4f89-11d3-9a0c-0305e82c3301'));
        assert.true(isOrderIdentifier('3F2504E0-4F89-11D3-9A0C-0305E82C3301'));
        assert.false(isOrderIdentifier('management'), 'a stray first segment');
        assert.false(isOrderIdentifier('driver_abc123'), 'another resource');
        assert.false(isOrderIdentifier('order_'), 'an empty id');
        assert.false(isOrderIdentifier('order_abc/def'));
        assert.false(isOrderIdentifier(''));
        assert.false(isOrderIdentifier(undefined));
        assert.false(isOrderIdentifier(42));
    });

    module('model', function (hooks) {
        hooks.beforeEach(function () {
            const log = (this.log = []);
            this.peeked = [];
            const peeked = () => this.peeked;
            this.owner.unregister('service:hostRouter');
            this.owner.register(
                'service:hostRouter',
                class extends Service {
                    transitionTo(name) {
                        log.push(['transitionTo', name]);
                        return 'transition';
                    }
                }
            );
            this.owner.register(
                'service:store',
                class extends Service {
                    peekAll() {
                        return peeked();
                    }
                    peekRecord() {
                        return null;
                    }
                    queryRecord(modelName, query) {
                        log.push(['queryRecord', modelName, query.public_id]);
                        return Promise.resolve({ id: query.public_id });
                    }
                }
            );
            this.route = this.owner.lookup('route:operations/orders/index/details');
        });

        test('a segment that is not an order goes back to the orders without querying', function (assert) {
            assert.strictEqual(this.route.model({ public_id: 'management' }), 'transition');
            assert.deepEqual(this.log, [['transitionTo', 'console.fleet-ops.operations.orders.index']]);
        });

        test('an order public_id is loaded', async function (assert) {
            const order = await this.route.model({ public_id: 'order_abc123' });
            assert.deepEqual(order, { id: 'order_abc123' });
            assert.deepEqual(this.log, [['queryRecord', 'order', 'order_abc123']]);
        });

        test('an order the store holds opens under any identifier it carries', async function (assert) {
            this.peeked = [{ id: 'legacy-id', public_id: 'legacy' }];
            await this.route.model({ public_id: 'legacy' });
            assert.notOk(
                this.log.some(([call]) => call === 'transitionTo'),
                'not sent back to the index'
            );
        });
    });

    test('setupController loads the activity and the full order side by side', async function (assert) {
        const route = this.owner.lookup('route:operations/orders/index/details');
        const started = [];
        const resolvers = [];
        const pending = (name) => () => {
            started.push(name);
            return new Promise((resolve) => resolvers.push(resolve));
        };
        const model = { meta: { _index_resource: true }, loadTrackingActivity: pending('activity'), reload: pending('reload') };
        let sessionSetUp = false;
        const controller = {
            syncCanvasContext() {},
            setupDetailsSession() {
                sessionSetUp = true;
            },
        };

        const setup = route.setupController(controller, model);
        await Promise.resolve();
        assert.deepEqual(started, ['activity', 'reload'], 'the reload does not wait for the activity');
        assert.false(sessionSetUp);

        resolvers.forEach((resolve) => resolve());
        await setup;
        assert.true(sessionSetUp, 'the details session starts once both have loaded');
    });

    test('setupController does not reload a full order', async function (assert) {
        const route = this.owner.lookup('route:operations/orders/index/details');
        const started = [];
        const model = {
            meta: {},
            loadTrackingActivity: () => started.push('activity'),
            reload: () => started.push('reload'),
        };

        await route.setupController({ syncCanvasContext() {}, setupDetailsSession() {} }, model);

        assert.deepEqual(started, ['activity']);
    });

    test('a list order opened by link is loaded once, and the map waits for its route', async function (assert) {
        const calls = [];
        const listed = { id: 'uuid-1', public_id: 'order_abc123', meta: { _index_resource: true }, loadTrackingActivity: async () => {}, reload: async () => calls.push('reload') };
        this.owner.register(
            'service:store',
            class extends Service {
                peekAll() {
                    return [listed];
                }
                async queryRecord() {
                    calls.push('load');
                    listed.meta = {};
                    return listed;
                }
            }
        );
        const route = this.owner.lookup('route:operations/orders/index/details');
        route.mapManager = {
            expectMove: () => {
                calls.push('expect a move');
                return () => calls.push('moved');
            },
        };

        const model = await route.model({ public_id: 'order_abc123' });
        await route.setupController({ syncCanvasContext() {}, setupDetailsSession: () => calls.push('route drawn') }, model);

        assert.deepEqual(calls, ['expect a move', 'load', 'route drawn', 'moved']);
    });

    test('a list order set up again while it loads is still loaded once, and the last setup releases the map', async function (assert) {
        const calls = [];
        let answer;
        const listed = { id: 'uuid-1', public_id: 'order_abc123', meta: { _index_resource: true }, loadTrackingActivity: async () => {}, reload: async () => calls.push('reload') };
        this.owner.register(
            'service:store',
            class extends Service {
                peekAll() {
                    return [listed];
                }
                queryRecord() {
                    calls.push('load');
                    return new Promise((resolve) => (answer = resolve));
                }
            }
        );
        const route = this.owner.lookup('route:operations/orders/index/details');
        route.mapManager = { expectMove: () => () => calls.push('moved') };
        const controller = { syncCanvasContext() {}, setupDetailsSession: () => calls.push('route drawn') };

        const model = await route.model({ public_id: 'order_abc123' });
        const setups = [route.setupController(controller, model), route.setupController(controller, model)];
        answer(listed);
        await Promise.all(setups);

        assert.deepEqual(calls, ['load', 'route drawn', 'moved']);
    });

    test('a list order whose load failed is reloaded', async function (assert) {
        const calls = [];
        const listed = { id: 'uuid-1', public_id: 'order_abc123', meta: { _index_resource: true }, loadTrackingActivity: async () => {}, reload: async () => calls.push('reload') };
        this.owner.register(
            'service:store',
            class extends Service {
                peekAll() {
                    return [listed];
                }
                async queryRecord() {
                    throw new Error('offline');
                }
            }
        );
        const route = this.owner.lookup('route:operations/orders/index/details');
        route.mapManager = {};

        const model = await route.model({ public_id: 'order_abc123' });
        await route.setupController({ syncCanvasContext() {}, setupDetailsSession() {} }, model);

        assert.deepEqual(calls, ['reload']);
    });
});
