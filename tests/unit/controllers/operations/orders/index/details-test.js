import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import Controller from '@ember/controller';
import Service from '@ember/service';

module('Unit | Controller | operations/orders/index/details', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        // The engine host provides these; the dummy app does not.
        this.owner.register('service:hostRouter', class extends Service {});
        this.owner.register('controller:operations.orders.index', class extends Controller {});
    });

    test('it exists', function (assert) {
        let controller = this.owner.lookup('controller:operations/orders/index/details');
        assert.ok(controller);
    });

    test('the overview tab links to the current order explicitly', function (assert) {
        const controller = this.owner.lookup('controller:operations/orders/index/details');
        controller.model = { public_id: 'order_abc123' };

        const [overview] = controller.tabs;

        assert.strictEqual(overview.route, 'operations.orders.index.details.index');
        assert.strictEqual(overview.model, 'order_abc123');
    });

    test('the order context goes on after the index switches to its map view', async function (assert) {
        const controller = this.owner.lookup('controller:operations/orders/index/details');
        const calls = [];
        controller.model = { tracking: 'FLE8980852752SG', public_id: 'order_abc', status: 'created' };
        controller.index = { changeLayout: (mode) => calls.push(`layout:${mode}`) };
        controller.canvasShell = { setContext: (crumbs, chips) => calls.push({ crumb: crumbs.at(-1).label, chips: chips.map((c) => c.label) }) };
        controller.setupRealtime = async () => {};
        controller.syncRoutingControl = async () => {};
        controller.syncMapContext = () => {};

        await controller.setupDetailsSession();

        assert.deepEqual(calls, ['layout:map', { crumb: 'FLE8980852752SG', chips: ['Created'] }]);
    });

    test('a session that starts after the order was closed does nothing', async function (assert) {
        const controller = this.owner.lookup('controller:operations/orders/index/details');
        const calls = [];
        controller.model = { tracking: 'FLE1', status: 'created' };
        controller.index = { changeLayout: () => calls.push('layout') };
        controller.canvasShell = { setContext: () => calls.push('context') };
        controller.setupRealtime = async () => calls.push('realtime');
        controller.hostRouter.currentRouteName = 'console.fleet-ops.operations.orders.index.index';

        await controller.setupDetailsSession();

        assert.deepEqual(calls, [], 'the index keeps its layout and context');
        assert.false(controller.isDetailsRouteCurrent);

        controller.hostRouter.currentRouteName = 'console.fleet-ops.operations.orders.index.details.index';
        assert.true(controller.isDetailsRouteCurrent);
    });

    test('refreshDetails refreshes only the order details route', async function (assert) {
        const controller = this.owner.lookup('controller:operations/orders/index/details');
        const route = this.owner.lookup('route:operations/orders/index/details');
        let refreshed = 0;
        route.refresh = () => {
            refreshed++;
            return Promise.resolve();
        };
        controller.hostRouter.refresh = () => assert.ok(false, 'the whole route tree is not refreshed');

        await controller.refreshDetails();

        assert.strictEqual(refreshed, 1);
    });

    test('refreshDetails ignores a refresh superseded by another transition', async function (assert) {
        const controller = this.owner.lookup('controller:operations/orders/index/details');
        const route = this.owner.lookup('route:operations/orders/index/details');
        const aborted = new Error('TransitionAborted');
        aborted.name = 'TransitionAborted';
        route.refresh = () => Promise.reject(aborted);

        await controller.refreshDetails();

        assert.ok(true, 'the aborted transition does not reject');
    });

    test('refreshDetails rethrows other errors', async function (assert) {
        const controller = this.owner.lookup('controller:operations/orders/index/details');
        const route = this.owner.lookup('route:operations/orders/index/details');
        route.refresh = () => Promise.reject(new Error('boom'));

        await assert.rejects(controller.refreshDetails(), /boom/);
    });

    module('drawing the route', function (hooks) {
        hooks.beforeEach(function () {
            const stops = [
                [1.3, 103.9],
                [1.4, 103.8],
            ];
            this.stops = stops;
            this.drawn = [];
            this.warnings = [];
            this.controller = this.owner.lookup('controller:operations/orders/index/details');
            this.controller.model = { public_id: 'order_a', status: 'started', routeWaypoints: stops };
            // What drawing asks of the map, and what it asks of the order besides the route.
            const stub = (name, value) => Object.defineProperty(this.controller, name, { value, configurable: true });
            stub('routingControlOptions', { tag: 'order-details:order_a', onRoutingError: () => {} });
            stub('refreshMarkers', async () => {});
            stub('canvasShell', { isCanvas: false });
            stub('intl', { t: (key) => key });
            stub('notifications', { warning: (message) => this.warnings.push(message) });
            stub('mapManager', {
                removeRoutingControl: () => {},
                clearRoutingControlsByTag: () => {},
                addRoutingControl: async (waypoints, options) => {
                    this.drawn.push(options.route ?? null);
                    if (this.fails && !options.route) {
                        this.whileRouting?.();
                        options.onRoutingError(new Error('no route'));
                        return null;
                    }
                    return waypoints.length ? { id: `route:${this.drawn.length}`, route: options.route ?? {} } : null;
                },
            });
        });

        test('a route that cannot be worked out is said, and its stops are drawn without it', async function (assert) {
            this.fails = true;

            await this.controller.syncRoutingControl();

            assert.deepEqual(this.warnings, ['live-map.route-not-drawn']);
            assert.strictEqual(this.drawn.length, 2);
            assert.deepEqual(this.drawn[1].waypoints, this.stops);
            assert.deepEqual(this.drawn[1].coordinates, [], 'no line');
            assert.strictEqual(this.controller.routingControl.id, 'route:2');
        });

        test('nothing is said of a route that is found, or of an order without stops', async function (assert) {
            await this.controller.syncRoutingControl();
            assert.strictEqual(this.controller.routingControl.id, 'route:1');

            this.controller.model = { public_id: 'order_b', status: 'created', routeWaypoints: [] };
            await this.controller.syncRoutingControl();

            assert.deepEqual(this.warnings, []);
            assert.deepEqual(this.drawn, [null, null]);
        });

        test('nothing is said once the order was closed while the route was worked out', async function (assert) {
            this.fails = true;
            this.whileRouting = () => this.controller.teardownRoutingControls();

            await this.controller.syncRoutingControl();

            assert.deepEqual(this.warnings, []);
            assert.strictEqual(this.drawn.length, 1);
        });
    });
});
