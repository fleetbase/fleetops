import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, settled } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import Service from '@ember/service';
import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { setComponentTemplate } from '@ember/component';
import { LIVE_MAP_BACKDROP } from '@fleetbase/fleetops-engine/utils/canvas-shell';

class BackdropStub {
    @tracked state = { layers: [], fitBounds: null, focus: null, mode: null };
    instances = [];
    setInstance(instance, name) {
        this.instances.push([instance, name]);
    }
}

class MapManagerStub extends Service {
    calls = [];
    _livemap = { id: 'livemap' };
    fitBounds(...args) {
        this.calls.push(['fitBounds', ...args]);
    }
    flyTo(...args) {
        this.calls.push(['flyTo', ...args]);
    }
    getZoom() {
        return 12;
    }
    setLivemap(livemap) {
        this.calls.push(['setLivemap', livemap]);
    }
    setActiveProvider(provider) {
        this.calls.push(['setActiveProvider', provider]);
    }
    setMapInstance(map) {
        this.calls.push(['setMapInstance', map]);
    }
}

class LeafletMapManagerStub extends Service {
    map = null;
    setMap(map) {
        this.map = map;
    }
}

class VisibilityStub extends Service {
    shown = [];
    hidden = [];
    showCategory(category) {
        this.shown.push(category);
    }
    hideCategory(category) {
        this.hidden.push(category);
    }
    reset() {
        this.shown = [];
        this.hidden = [];
    }
}

module('Integration | Component | map/backdrop-live-map', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:map-manager', MapManagerStub);
        this.owner.register('service:leaflet-map-manager', LeafletMapManagerStub);
        this.owner.register('service:leaflet-layer-visibility-manager', VisibilityStub);

        // Stand-in for Map::LeafletLiveMap: exposes its @onLoad so the test loads a map.
        const test = this;
        class LiveMapStub extends Component {
            constructor() {
                super(...arguments);
                test.load = (map) => this.args.onLoad({ target: map });
            }
        }
        setComponentTemplate(hbs`<div data-test-live-map-stub></div>`, LiveMapStub);
        this.owner.register('component:map/leaflet-live-map', LiveMapStub);

        this.backdrop = new BackdropStub();
        this.leafletMap = { getPane() {}, livemap: { id: 'leaflet-livemap' } };
    });

    test('it renders the provider-agnostic live map and registers the loaded map with the backdrop', async function (assert) {
        await render(hbs`<Map::BackdropLiveMap @backdrop={{this.backdrop}} />`);
        assert.dom('[data-test-fleetops-backdrop-live-map] [data-test-live-map-stub]').exists();

        this.load(this.leafletMap);
        assert.deepEqual(this.backdrop.instances, [[this.leafletMap, LIVE_MAP_BACKDROP]]);
    });

    test('without requests it shows drivers and vehicles; requests pick the categories', async function (assert) {
        const visibility = this.owner.lookup('service:leaflet-layer-visibility-manager');
        await render(hbs`<Map::BackdropLiveMap @backdrop={{this.backdrop}} />`);
        this.load(this.leafletMap);

        assert.deepEqual(visibility.shown, ['drivers', 'vehicles']);
        assert.deepEqual(visibility.hidden, ['places']);

        visibility.reset();
        this.backdrop.state = { layers: [{ owner: 'fleet-ops:orders', layers: ['places'] }] };
        await settled();
        assert.deepEqual(visibility.shown, ['places']);
        assert.deepEqual(visibility.hidden, ['drivers', 'vehicles']);
    });

    test('it reclaims the map services when another map took them', async function (assert) {
        const mapManager = this.owner.lookup('service:map-manager');
        const leafletMapManager = this.owner.lookup('service:leaflet-map-manager');
        await render(hbs`<Map::BackdropLiveMap @backdrop={{this.backdrop}} />`);
        this.load(this.leafletMap);

        assert.strictEqual(leafletMapManager.map, this.leafletMap, 'points the services at the backdrop map');
        assert.deepEqual(mapManager.calls, [
            ['setLivemap', this.leafletMap.livemap],
            ['setActiveProvider', 'leaflet'],
            ['setMapInstance', this.leafletMap],
        ]);

        mapManager.calls = [];
        this.backdrop.state = { layers: [] };
        await settled();
        assert.deepEqual(mapManager.calls, [], 'nothing to do while they still point at it');
    });

    test('it applies fitBounds and focus once per request', async function (assert) {
        const mapManager = this.owner.lookup('service:map-manager');
        await render(hbs`<Map::BackdropLiveMap @backdrop={{this.backdrop}} />`);
        this.load(this.leafletMap);
        mapManager.calls = [];

        const bounds = [
            [1, 2],
            [3, 4],
        ];
        const focus = { latitude: 1.3, longitude: 103.8 };
        this.backdrop.state = { layers: [], fitBounds: bounds, focus };
        await settled();
        assert.deepEqual(mapManager.calls, [
            ['fitBounds', bounds, { padding: [48, 48] }],
            ['flyTo', 1.3, 103.8, 12],
        ]);

        mapManager.calls = [];
        this.backdrop.state = { layers: [], fitBounds: bounds, focus };
        await settled();
        assert.deepEqual(mapManager.calls, [], 'the same bounds and focus are not applied again');

        this.backdrop.state = { layers: [], fitBounds: null, focus: { latitude: 'x', longitude: 2, zoom: 9 } };
        await settled();
        assert.deepEqual(mapManager.calls, [], 'an invalid focus is ignored');

        this.backdrop.state = { layers: [], fitBounds: bounds, focus: { latitude: 5, longitude: 6, zoom: 9 } };
        await settled();
        assert.deepEqual(
            mapManager.calls,
            [
                ['fitBounds', bounds, { padding: [48, 48] }],
                ['flyTo', 5, 6, 9],
            ],
            'cleared then requested again applies again'
        );

        mapManager.calls = [];
        this.backdrop.state = null;
        await settled();
        assert.deepEqual(mapManager.calls, [], 'no state');
    });

    test('a Google map (no Leaflet panes) is registered but its layers are left alone', async function (assert) {
        const visibility = this.owner.lookup('service:leaflet-layer-visibility-manager');
        const mapManager = this.owner.lookup('service:map-manager');
        const googleMap = { provider: 'google' };
        await render(hbs`<Map::BackdropLiveMap @backdrop={{this.backdrop}} />`);
        this.load(googleMap);

        assert.deepEqual(this.backdrop.instances, [[googleMap, LIVE_MAP_BACKDROP]]);
        assert.deepEqual(visibility.shown, []);
        assert.deepEqual(mapManager.calls, [], 'no Leaflet reclaim');
    });

    test('state changes before the map loads wait for it; destroy unregisters the map', async function (assert) {
        this.show = true;
        await render(hbs`{{#if this.show}}<Map::BackdropLiveMap @backdrop={{this.backdrop}} />{{/if}}`);

        this.backdrop.state = { layers: [{ owner: 'x', layers: ['drivers'] }] };
        await settled();
        assert.deepEqual(this.owner.lookup('service:leaflet-layer-visibility-manager').shown, [], 'nothing applied before load');

        this.load(null);
        assert.deepEqual(this.backdrop.instances, [[null, LIVE_MAP_BACKDROP]], 'a load without a map');

        this.set('show', false);
        await settled();
        assert.deepEqual(this.backdrop.instances.at(-1), [null, LIVE_MAP_BACKDROP], 'unregisters on destroy');
    });

    test('it falls back to the canvas-shell backdrop service', async function (assert) {
        const backdrop = this.backdrop;
        this.owner.register(
            'service:canvas-shell',
            class extends Service {
                backdrop = backdrop;
            }
        );
        await render(hbs`<Map::BackdropLiveMap />`);
        this.load(this.leafletMap);
        assert.deepEqual(backdrop.instances, [[this.leafletMap, LIVE_MAP_BACKDROP]]);
    });
});
