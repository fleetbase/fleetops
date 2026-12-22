import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';

function installGoogleMapsStub(context) {
    class StubMap {
        constructor(_element, options = {}) {
            this.options = options;
            this.mapTypeIds = [options.mapTypeId];
            this.setOptionsCalls = [];
            context.map = this;
        }

        setMapTypeId(mapTypeId) {
            this.mapTypeIds.push(mapTypeId);
        }

        getMapTypeId() {
            return this.mapTypeIds[this.mapTypeIds.length - 1];
        }

        setOptions(options = {}) {
            this.setOptionsCalls.push(options);
            this.options = {
                ...this.options,
                ...options,
            };
        }
    }

    class StubTrafficLayer {
        constructor() {
            this.setMapCalls = [];
            context.trafficLayers.push(this);
        }

        setMap(map) {
            this.setMapCalls.push(map);
        }
    }

    class StubTransitLayer {
        constructor() {
            this.setMapCalls = [];
            context.transitLayers.push(this);
        }

        setMap(map) {
            this.setMapCalls.push(map);
        }
    }

    class StubDrawingManager {
        addListener() {}
        setMap() {}
    }

    const googleStub = {
        maps: {
            MapTypeId: {
                ROADMAP: 'roadmap',
            },
            // The draw tool projects through an OverlayView it puts on the map.
            OverlayView: class OverlayView {
                setMap() {}
            },
            drawing: {
                OverlayType: {
                    POLYGON: 'polygon',
                    CIRCLE: 'circle',
                    RECTANGLE: 'rectangle',
                    POLYLINE: 'polyline',
                    MARKER: 'marker',
                },
            },
            event: {
                trigger() {},
            },
            importLibrary(name) {
                if (name === 'maps') {
                    return Promise.resolve({
                        Map: StubMap,
                        TrafficLayer: StubTrafficLayer,
                        TransitLayer: StubTransitLayer,
                    });
                }

                if (name === 'marker') {
                    return Promise.resolve({
                        AdvancedMarkerElement: class AdvancedMarkerElement {},
                    });
                }

                if (name === 'drawing') {
                    return Promise.resolve({
                        DrawingManager: StubDrawingManager,
                    });
                }

                return Promise.resolve({});
            },
        },
    };

    window.google = googleStub;
    globalThis.google = googleStub;
}

module('Unit | Service | map-adapter/google', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.originalGoogle = window.google;
        this.originalGlobalGoogle = globalThis.google;
        this.map = null;
        this.trafficLayers = [];
        this.transitLayers = [];
        installGoogleMapsStub(this);
    });

    hooks.afterEach(function () {
        const service = this.owner.lookup('service:map-adapter/google');
        service.destroyMap();
        window.google = this.originalGoogle;
        globalThis.google = this.originalGlobalGoogle;
    });

    test('it applies google traffic and transit layers during initialization', async function (assert) {
        const service = this.owner.lookup('service:map-adapter/google');

        await service.initializeMap(document.createElement('div'), {
            mapTypeId: 'satellite',
            showTrafficLayer: true,
            showTransitLayer: true,
        });

        assert.strictEqual(this.map.mapTypeIds[this.map.mapTypeIds.length - 1], 'satellite');
        assert.strictEqual(this.trafficLayers.length, 1);
        assert.deepEqual(this.trafficLayers[0].setMapCalls, [this.map]);
        assert.strictEqual(this.transitLayers.length, 1);
        assert.deepEqual(this.transitLayers[0].setMapCalls, [this.map]);
    });

    test('it removes google traffic and transit layers when view settings are disabled', async function (assert) {
        const service = this.owner.lookup('service:map-adapter/google');

        await service.initializeMap(document.createElement('div'), {
            mapTypeId: 'roadmap',
            showTrafficLayer: true,
            showTransitLayer: true,
        });

        const trafficLayer = this.trafficLayers[0];
        const transitLayer = this.transitLayers[0];

        await service.applyViewSettings({
            mapTypeId: 'terrain',
            showTrafficLayer: false,
            showTransitLayer: false,
        });

        assert.strictEqual(this.map.mapTypeIds[this.map.mapTypeIds.length - 1], 'terrain');
        assert.deepEqual(trafficLayer.setMapCalls, [this.map, null]);
        assert.deepEqual(transitLayer.setMapCalls, [this.map, null]);
    });

    test('it does not include the hidden transit style when transit layer is enabled', async function (assert) {
        const service = this.owner.lookup('service:map-adapter/google');

        await service.initializeMap(document.createElement('div'), {
            showTransitLayer: true,
        });

        const transitStyle = this.map.options.styles.find((style) => style.featureType === 'transit');

        assert.strictEqual(transitStyle, undefined);
    });

    test('a dark theme without a Map ID styles roadmap and terrain, and restyles in place', async function (assert) {
        const service = this.owner.lookup('service:map-adapter/google');
        const isDark = (styles) => styles.some((style) => style.featureType === 'landscape' && style.elementType === 'geometry');

        await service.initializeMap(document.createElement('div'), { theme: 'dark', mapTypeId: 'roadmap' });
        const map = this.map;

        assert.true(isDark(map.options.styles), 'made dark');
        assert.notOk('colorScheme' in map.options, 'no colorScheme without a Map ID');

        assert.strictEqual(service.applyTheme('dark'), 'unchanged');
        assert.strictEqual(service.applyTheme('light'), 'restyled');
        assert.false(isDark(map.options.styles), 'light again, on the same map');
        assert.strictEqual(this.map, map, 'the map was not made again');

        await service.applyViewSettings({ mapTypeId: 'satellite' });
        assert.strictEqual(service.applyTheme('dark'), 'restyled');
        assert.false(isDark(map.options.styles), 'satellite keeps its imagery untouched');

        await service.applyViewSettings({ mapTypeId: 'terrain' });
        assert.true(isDark(map.options.styles), 'terrain takes the theme');
    });

    test('a Map ID map gets colorScheme at creation and asks to be made again', async function (assert) {
        const service = this.owner.lookup('service:map-adapter/google');

        await service.initializeMap(document.createElement('div'), { mapId: 'abc', theme: 'dark' });
        assert.strictEqual(this.map.options.colorScheme, 'DARK');

        assert.strictEqual(service.applyTheme('light'), 'recreate');
        assert.strictEqual(service.applyTheme('light'), 'unchanged', 'the theme is remembered');

        await service.initializeMap(document.createElement('div'), { mapId: 'abc' });
        assert.strictEqual(this.map.options.colorScheme, 'LIGHT');
    });

    test('there is no theme to apply without a map', function (assert) {
        const service = this.owner.lookup('service:map-adapter/google');
        service.destroyMap();

        assert.strictEqual(service.applyTheme('dark'), 'unchanged');
    });
});
