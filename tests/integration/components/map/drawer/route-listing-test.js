import Service from '@ember/service';
import Evented from '@ember/object/evented';
import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, click, fillIn, findAll, settled } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import { routeLine } from '@fleetbase/fleetops-engine/components/map/drawer/route-listing';

const stop = (id, timing, lat = 1.3, lng = 103.8) => ({
    id,
    name: `Stop ${id}`,
    status: timing === 'on_time' ? 'completed' : 'pending',
    timing,
    location: { latitude: lat, longitude: lng },
});

const manifests = [
    {
        id: 'MAN-1',
        state: 'delayed',
        late_s: 720,
        done: 1,
        total: 3,
        driver: { name: 'Ana Lim' },
        vehicle: { name: 'Van 4' },
        stops: [stop('s1', 'on_time', 1.3, 103.8), stop('s2', 'delayed', 1.4, 103.9), stop('s3', 'upcoming', 1.35, 103.85)],
    },
    { id: 'MAN-2', state: 'scheduled', done: 0, total: 1, driver: { name: 'Ben Tan' }, stops: [stop('s4', 'upcoming')] },
];

class FetchStub extends Service {
    calls = [];
    get(url, params) {
        this.calls.push([url, params]);
        if (params?.manifest) {
            // `_p~iF~ps|U_ulLnnqC` is (38.5, -120.2) then (40.7, -120.95).
            return Promise.resolve({ manifests: [{ id: params.manifest, route: { polyline: '_p~iF~ps|U_ulLnnqC' } }] });
        }
        return Promise.resolve({ manifests });
    }
}

class MapManagerStub extends Service {
    calls = [];
    fitBounds(bounds) {
        this.calls.push(['fitBounds', bounds]);
    }
    flyTo(lat, lng, zoom) {
        this.calls.push(['flyTo', lat, lng, zoom]);
    }
    addPolyline(id, line) {
        this.calls.push(['addPolyline', id, line.length]);
    }
    addMarker(id) {
        this.calls.push(['addMarker', id]);
    }
    removeOverlay(id) {
        this.calls.push(['removeOverlay', id]);
    }
    removeMarker(id) {
        this.calls.push(['removeMarker', id]);
    }
    of(kind) {
        return this.calls.filter((call) => call[0] === kind);
    }
}

class RouterStub extends Service.extend(Evented) {
    currentRouteName = 'console.fleet-ops.operations.orders.index.index';
    transitions = [];
    transitionTo(...args) {
        this.transitions.push(args);
    }
}

module('Integration | Component | map/drawer/route-listing (#377)', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:fetch', FetchStub);
        this.owner.register('service:map-manager', MapManagerStub);
        this.owner.register('service:host-router', RouterStub);
        this.owner.lookup('service:intl').setLocale(['en-us']);
    });

    test('a route line is its road, else straight lines through its stops', function (assert) {
        const road = routeLine('_p~iF~ps|U_ulLnnqC', []);
        assert.true(road.road);
        assert.deepEqual(road.line, [
            [38.5, -120.2],
            [40.7, -120.95],
        ]);

        const straight = routeLine(null, manifests[0].stops);
        assert.false(straight.road);
        assert.strictEqual(straight.line.length, 3);
    });

    test('it loads the day without geometry, counts it for the tab and shows the active routes', async function (assert) {
        await render(hbs`<Map::Drawer::RouteListing />`);

        assert.deepEqual(this.owner.lookup('service:fetch').calls[0], ['fleet-ops/manifests/day', { geometry: 0 }]);
        assert.strictEqual(this.owner.lookup('service:map-drawer').counts.Routes, 2, 'the Routes tab shows how many');
        assert.deepEqual(
            findAll('[data-test-route-row]').map((el) => el.dataset.testRouteRow),
            ['MAN-1'],
            'active keeps the delayed route and leaves the scheduled one'
        );
        assert.dom('[data-test-route-filter="active"]').hasAttribute('data-count', '1');
        assert.dom('[data-test-route-filter="scheduled"]').hasAttribute('data-count', '1');
        assert.dom('[data-test-route-row="MAN-1"] [data-test-route-stop]').exists({ count: 3 });
        assert.dom('[data-test-route-row="MAN-1"] [data-test-route-stop="delayed"]').hasText('!');
        assert.dom('[data-test-route-row="MAN-1"]').includesText('1 / 3');
    });

    test('on the canvas its filters and search sit in the Scope header', async function (assert) {
        this.set('ready', false);
        await render(hbs`<div id="scope-slot"></div>{{#if this.ready}}<Map::Drawer::RouteListing />{{/if}}`);
        this.owner.lookup('service:map-drawer').setToolbarSlot(document.querySelector('#scope-slot'));
        this.set('ready', true);
        await settled();

        assert.dom('#scope-slot [data-test-route-search]').exists('in the header slot');
        assert.dom('#scope-slot [data-test-route-filter]').exists({ count: 4 });
        assert.dom('.fleetops-route-listing-toolbar').doesNotExist('not on a row of its own');

        this.owner.lookup('service:map-drawer').clearToolbarSlot();
        await settled();
        assert.dom('.fleetops-route-listing-toolbar [data-test-route-search]').exists('without a header, on its own row');
    });

    test('an open order has the map to itself; the day’s routes come back when it closes', async function (assert) {
        const map = this.owner.lookup('service:map-manager');
        const router = this.owner.lookup('service:host-router');
        this.owner.lookup('service:map-drawer').isMinimized = false;
        await render(hbs`<Map::Drawer::RouteListing />`);
        const drawn = map.of('addMarker').length;
        assert.strictEqual(drawn, 4, 'every stop of the day');

        router.currentRouteName = 'console.fleet-ops.operations.orders.index.details.index';
        router.trigger('routeDidChange');
        await settled();
        assert.strictEqual(map.of('removeMarker').filter(([, id]) => /:stop:/.test(id)).length, 4, 'all taken off');
        assert.strictEqual(map.of('addMarker').length, drawn);

        router.currentRouteName = 'console.fleet-ops.operations.orders.index.index';
        router.trigger('routeDidChange');
        await settled();
        assert.strictEqual(map.of('addMarker').length, drawn * 2, 'and drawn again');
    });

    test('a filter and the search narrow the routes', async function (assert) {
        await render(hbs`<Map::Drawer::RouteListing />`);

        await click('[data-test-route-filter="scheduled"]');
        assert.deepEqual(
            findAll('[data-test-route-row]').map((el) => el.dataset.testRouteRow),
            ['MAN-2']
        );

        await fillIn('[data-test-route-search]', 'ana');
        assert.dom('[data-test-route-row]').doesNotExist();
    });

    test('a route is drawn with its road line and numbered stops; choosing it again clears it', async function (assert) {
        await render(hbs`<Map::Drawer::RouteListing />`);
        const map = this.owner.lookup('service:map-manager');
        const fetch = this.owner.lookup('service:fetch');

        await click('[data-test-route-row="MAN-1"]');
        assert.deepEqual(map.of('fitBounds')[0], [
            'fitBounds',
            [
                [1.3, 103.8],
                [1.4, 103.9],
            ],
        ]);
        assert.deepEqual(fetch.calls[1], ['fleet-ops/manifests/day', { manifest: 'MAN-1', geometry: 1 }], 'only its own geometry');
        assert.deepEqual(
            map.of('addPolyline').map((call) => call[1]),
            ['scope-route:casing', 'scope-route:line']
        );
        assert.strictEqual(map.of('addPolyline')[0][2], 2, 'the road line');
        assert.strictEqual(map.of('addMarker').length, 3, 'a marker per stop');
        assert.dom('[data-test-route-row="MAN-1"]').hasClass('is-selected');

        await click('[data-test-route-row="MAN-1"]');
        assert.deepEqual(
            map.of('removeOverlay').map((call) => call[1]),
            ['scope-route:casing', 'scope-route:line']
        );
        assert.strictEqual(map.of('removeMarker').length, 3);
        assert.dom('[data-test-route-row="MAN-1"]').doesNotHaveClass('is-selected');

        await click('[data-test-route-row="MAN-1"]');
        assert.strictEqual(fetch.calls.length, 2, 'the line is fetched once');
    });

    test('closing Scope takes the route off the map', async function (assert) {
        await render(hbs`<Map::Drawer::RouteListing />`);
        const map = this.owner.lookup('service:map-manager');

        await click('[data-test-route-row="MAN-1"]');
        this.owner.lookup('service:map-drawer').trigger('minimized', {});
        assert.strictEqual(map.of('removeOverlay').length, 2);
        assert.strictEqual(map.of('removeMarker').length, 3);
    });

    test('a stop flies to it and ↗ opens the route', async function (assert) {
        await render(hbs`<Map::Drawer::RouteListing />`);
        const map = this.owner.lookup('service:map-manager');

        await click('[data-test-route-row="MAN-1"] [data-test-route-stop="delayed"]');
        assert.deepEqual(map.of('flyTo')[0], ['flyTo', 1.4, 103.9, 16]);
        assert.strictEqual(map.of('fitBounds').length, 0, 'the stop does not also choose the route');

        await click('[data-test-route-row="MAN-1"] [data-test-route-open]');
        assert.deepEqual(this.owner.lookup('service:host-router').transitions, [['console.fleet-ops.operations.routes.index', { queryParams: { manifest: 'MAN-1' } }]]);
    });
});
