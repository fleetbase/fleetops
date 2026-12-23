import { module, test } from 'qunit';
import CustomerOrdersComponent from '@fleetbase/fleetops-engine/components/customer/orders';

/** The customer orders map without rendering: only what drawing a route reads. */
function ordersMap({ ensure, get, map = { stop() {}, flyTo() {} } } = {}) {
    const instance = Object.create(CustomerOrdersComponent.prototype);
    Object.defineProperty(instance, 'currentUser', { value: { getOption: (key, fallback) => fallback } });
    Object.defineProperty(instance, 'leafletRoutingControl', { value: { ensure, get } });
    instance.map = map;
    instance.getRouteCoordinatesFromOrder = () => [
        [1.3, 103.8],
        [1.35, 103.9],
    ];
    return instance;
}

function deferred() {
    let resolve;
    const promise = new Promise((res) => (resolve = res));
    return { promise, resolve };
}

module('Unit | Component | customer/orders (order route, A6)', function () {
    test('the route waits for the router extension before it is drawn', async function (assert) {
        const loading = deferred();
        const calls = [];
        const component = ordersMap({
            ensure: (name) => {
                calls.push(['ensure', name]);
                return loading.promise;
            },
            get: (name) => {
                calls.push(['get', name]);
                throw new Error('drawn');
            },
        });

        const drawing = component.displayOrderRoute();
        await Promise.resolve();
        assert.deepEqual(calls, [['ensure', 'valhalla']], 'the router is not read while its extension loads');

        loading.resolve();
        await assert.rejects(drawing, /drawn/);
        assert.deepEqual(calls.at(-1), ['get', 'valhalla'], 'then the loaded router draws the route');
    });

    test('a newer route, or closing the order, supersedes a route still waiting for its router', async function (assert) {
        const loads = [];
        let drawn = 0;
        const component = ordersMap({
            ensure: () => {
                const load = deferred();
                loads.push(load);
                return load.promise;
            },
            get: () => {
                drawn++;
                throw new Error('drawn');
            },
        });

        const first = component.displayOrderRoute();
        const second = component.displayOrderRoute();
        loads[0].resolve();
        await first;
        assert.strictEqual(drawn, 0, 'the first request was superseded');

        component.removeRouteControl();
        loads[1].resolve();
        await second;
        assert.strictEqual(drawn, 0, 'closing the order drops the pending route');
    });

    test('a map that went while the router loaded draws nothing', async function (assert) {
        const loading = deferred();
        let drawn = 0;
        const component = ordersMap({ ensure: () => loading.promise, get: () => drawn++ });

        const drawing = component.displayOrderRoute();
        component.map = null;
        loading.resolve();
        await drawing;

        assert.strictEqual(drawn, 0);
    });
});
