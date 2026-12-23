import { module, test } from 'qunit';
import {
    BackdropTarget,
    backdropTargetFor,
    DEFAULT_LIVE_MAP_LAYERS,
    LIVE_MAP_BACKDROP,
    LIVE_MAP_BACKDROP_ROUTES,
    hasComponent,
    isBackdropService,
    liveMapBackdropTarget,
    lookupOptional,
    requestedLayerIds,
    requestedLayerFilter,
    effectiveLayerGroups,
    exclusiveLayers,
} from '@fleetbase/fleetops-engine/utils/canvas-shell';

module('Unit | Utility | canvas-shell', function () {
    test('it names the live map backdrop and its routes', function (assert) {
        assert.strictEqual(LIVE_MAP_BACKDROP, 'fleet-ops:live-map');
        assert.deepEqual(LIVE_MAP_BACKDROP_ROUTES, ['console.fleet-ops']);
    });

    test('lookupOptional returns null instead of throwing', function (assert) {
        assert.strictEqual(lookupOptional(null, 'service:x'), null, 'no owner');
        assert.strictEqual(lookupOptional({}, 'service:x'), null, 'owner without lookup');
        assert.strictEqual(lookupOptional({ lookup: () => undefined }, 'service:x'), null, 'unregistered');
        assert.strictEqual(
            lookupOptional(
                {
                    lookup() {
                        throw new Error('nope');
                    },
                },
                'service:x'
            ),
            null,
            'a throwing lookup'
        );
        const service = {};
        assert.strictEqual(lookupOptional({ lookup: (name) => (name === 'service:x' ? service : null) }, 'service:x'), service, 'found');
    });

    test('hasComponent checks the owner for a component factory', function (assert) {
        assert.false(hasComponent(null, 'sheet'), 'no owner');
        assert.false(hasComponent({}, 'sheet'), 'owner without factoryFor');
        assert.true(hasComponent({ factoryFor: (name) => (name === 'component:sheet' ? {} : undefined) }, 'sheet'), 'registered');
        assert.false(hasComponent({ factoryFor: () => undefined }, 'sheet'), 'missing');
        assert.false(
            hasComponent(
                {
                    factoryFor() {
                        throw new Error('nope');
                    },
                },
                'sheet'
            ),
            'a throwing factoryFor'
        );
    });

    test('isBackdropService needs request and release', function (assert) {
        assert.false(isBackdropService(null));
        assert.false(isBackdropService({ request() {} }));
        assert.true(isBackdropService({ request() {}, release() {} }));
    });

    test('requestedLayerIds unions every owner and falls back to the defaults', function (assert) {
        assert.deepEqual(requestedLayerIds(null), DEFAULT_LIVE_MAP_LAYERS, 'no state');
        assert.deepEqual(requestedLayerIds({ layers: [] }), DEFAULT_LIVE_MAP_LAYERS, 'no requests');
        assert.deepEqual(requestedLayerIds({ layers: [{ owner: 'a', layers: [] }] }), DEFAULT_LIVE_MAP_LAYERS, 'empty request');
        assert.deepEqual(
            requestedLayerIds({
                layers: [
                    { owner: 'a', layers: ['drivers', { id: 'orders' }] },
                    { owner: 'b', layers: [{ type: 'places' }, 'drivers', null, { id: '' }, 42] },
                    { owner: 'c', layers: 'not-an-array' },
                    null,
                ],
            }),
            ['drivers', 'orders', 'places']
        );
    });

    test('BackdropTarget holds one element and only clears its own', function (assert) {
        const target = new BackdropTarget();
        const first = document.createElement('div');
        const second = document.createElement('div');

        assert.strictEqual(target.element, null);
        target.set(first);
        assert.strictEqual(target.element, first);
        target.clear(second);
        assert.strictEqual(target.element, first, 'clearing another element keeps the current one');
        target.clear(first);
        assert.strictEqual(target.element, null);
        target.set(second);
        target.clear();
        assert.strictEqual(target.element, null, 'clear() with no element always clears');
        target.set(undefined);
        assert.strictEqual(target.element, null);
        assert.ok(liveMapBackdropTarget instanceof BackdropTarget, 'a shared holder is exported');
    });

    test('backdropTargetFor gives a split pane instance its own holder', function (assert) {
        const owner = (pane) => ({ lookup: (name) => (name === 'config:split-pane' ? pane : undefined) });
        assert.strictEqual(backdropTargetFor(null), liveMapBackdropTarget, 'no owner: the shared holder');
        assert.strictEqual(backdropTargetFor(owner(undefined)), liveMapBackdropTarget, 'the main instance: the shared holder');
        assert.strictEqual(backdropTargetFor({ isDestroyed: true, lookup: () => ({}) }), liveMapBackdropTarget, 'a destroyed owner');
        assert.strictEqual(
            backdropTargetFor({
                lookup() {
                    throw new Error('x');
                },
            }),
            liveMapBackdropTarget,
            'a failing lookup'
        );

        const pane = owner({ url: '/fleet-ops' });
        const target = backdropTargetFor(pane);
        assert.ok(target instanceof BackdropTarget);
        assert.notStrictEqual(target, liveMapBackdropTarget);
        assert.strictEqual(backdropTargetFor(pane), target, 'one per pane');
        assert.notStrictEqual(backdropTargetFor(owner({})), target, 'another pane, another holder');
    });

    test('exclusiveLayers keeps only the named drivers', function (assert) {
        assert.deepEqual(exclusiveLayers({ driverIds: ['d1', null, 'driver_x', undefined] }), [{ id: 'drivers', ids: ['d1', 'driver_x'], exclusive: true }]);
        assert.deepEqual(exclusiveLayers(), [{ id: 'drivers', ids: [], exclusive: true }], 'no driver: no drivers');
    });

    test('an exclusive request sets every other owner aside, the latest one wins', function (assert) {
        const orders = { owner: 'orders', layers: ['drivers', 'vehicles', 'orders'] };
        const first = { owner: 'details-a', layers: exclusiveLayers({ driverIds: ['a'] }) };
        const second = { owner: 'details-b', layers: exclusiveLayers({ driverIds: ['b'] }) };

        assert.deepEqual(effectiveLayerGroups({ layers: [orders] }), [orders], 'no exclusive request: every owner');
        assert.deepEqual(effectiveLayerGroups({ layers: [orders, first] }), [first]);
        assert.deepEqual(effectiveLayerGroups({ layers: [orders, first, second] }), [second], 'the latest exclusive request');
        assert.deepEqual(effectiveLayerGroups(null), [], 'no state');

        const filter = requestedLayerFilter({ layers: [orders, first] });
        assert.deepEqual([...filter.drivers], ['a'], "only the order's driver");
        assert.false(filter.vehicles, 'vehicles hidden');
        assert.false(filter.places, 'places hidden');
        assert.deepEqual(requestedLayerIds({ layers: [orders, first] }), ['drivers']);
    });
});
