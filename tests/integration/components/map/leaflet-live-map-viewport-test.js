import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, settled, waitUntil } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import Service from '@ember/service';
import Component from '@glimmer/component';
import { setComponentTemplate } from '@ember/component';
import { initialize as registerTrackingMarker } from '@fleetbase/fleetops-engine/instance-initializers/register-leaflet-tracking-marker';

const LIMIT = 500;

/**
 * Map::LeafletLiveMap with its services stubbed and its Google branch replaced by a
 * stand-in that hands the test the args the live map passes it. The live map itself
 * is reached through `mapManager.setLivemap`, which it calls as its map loads.
 */
module('Integration | Component | map/leaflet-live-map (viewport loads and tracked markers, A4)', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        const test = this;
        this.requests = [];
        this.tracker = [];
        this.response = () => [];

        const stub = (name, body) => this.owner.register(`service:${name}`, body);
        stub('hostRouter', class extends Service {});
        stub(
            'universe',
            class extends Service {
                on() {}
                off() {}
                trigger() {}
                set() {}
            }
        );
        stub(
            'universe/menu-service',
            class extends Service {
                getMenuItems() {
                    return [];
                }
            }
        );
        stub(
            'location',
            class extends Service {
                getLatitude() {
                    return 1.3;
                }
                getLongitude() {
                    return 103.8;
                }
                getZoom() {
                    return null;
                }
            }
        );
        stub(
            'current-user',
            class extends Service {
                companyId = null;
                on() {}
                off() {}
                getOption(key, fallback) {
                    return fallback;
                }
            }
        );
        stub(
            'geofence',
            class extends Service {
                onRemoved() {
                    return () => {};
                }
                toggleDrawControl() {}
            }
        );
        stub(
            'map-settings',
            class extends Service {
                isGoogleMaps = true;
                fitMapToVehicles = false;
            }
        );
        stub(
            'abilities',
            class extends Service {
                can() {
                    return true;
                }
                cannot() {
                    return false;
                }
            }
        );
        stub(
            'fetch',
            class extends Service {
                get(url, params) {
                    test.requests.push([url.replace('fleet-ops/live/', ''), params]);
                    return Promise.resolve(test.response(url));
                }
            }
        );
        stub(
            'service-area-actions',
            class extends Service {
                serviceAreas = [];
                loadAll = { perform: () => Promise.resolve([]) };
            }
        );
        stub(
            'map-manager',
            class extends Service {
                setLivemap(livemap) {
                    test.livemap = livemap;
                }
                setActiveProvider() {}
                setMapInstance() {}
                getContextMenuItems() {
                    return [];
                }
                pointBox() {
                    return null;
                }
                viewArea() {
                    return null;
                }
            }
        );
        stub(
            'leaflet-map-manager',
            class extends Service {
                setMap() {}
                setDrawControl() {}
                setDrawControlFeatureGroup() {}
            }
        );
        // No carrier is on: the map asks for no carriers' drivers.
        stub(
            'carrier-dispatch',
            class extends Service {
                usable = false;
                loadUsable() {
                    return Promise.resolve([]);
                }
            }
        );
        stub(
            'leaflet-contextmenu-manager',
            class extends Service {
                createContextMenu() {
                    return {};
                }
            }
        );
        stub(
            'leaflet-layer-visibility-manager',
            class extends Service {
                registerLayer() {}
            }
        );
        stub(
            'map-layers',
            class extends Service {
                shows() {
                    return true;
                }
            }
        );
        stub(
            'movement-tracker',
            class extends Service {
                track(record, { owner }) {
                    test.tracker.push(['track', record.id, owner.name]);
                }
                untrack(record, { owner }) {
                    test.tracker.push(['untrack', record.id, owner.name]);
                }
            }
        );
        stub(
            'sandbox',
            class extends Service {
                revision = 0;
            }
        );

        class GoogleLiveMapStub extends Component {
            constructor() {
                super(...arguments);
                test.google = this.args;
            }
        }
        setComponentTemplate(hbs`<div data-test-google-live-map-stub></div>`, GoogleLiveMapStub);
        this.owner.register('component:map/google-live-map', GoogleLiveMapStub);

        this.bounds = null;
        this.live = (since = 0) => this.requests.slice(since).filter(([path]) => ['vehicles', 'drivers', 'places'].includes(path));
        this.sandbox = () => this.owner.lookup('service:sandbox');
    });

    hooks.afterEach(function () {
        this.container?.remove();
        this.restorePlugins?.();
    });

    /** A Leaflet-like map whose container the test sizes. */
    function leafletMap(test, { width = 0, height = 0 } = {}) {
        const container = document.createElement('div');
        container.style.width = `${width}px`;
        container.style.height = `${height}px`;
        document.body.appendChild(container);
        test.container = container;
        test.invalidated = 0;
        return {
            getContainer: () => container,
            getSize: () => ({ x: 0, y: 0 }),
            invalidateSize: () => test.invalidated++,
            getBounds: () => test.bounds,
        };
    }

    /** Render, load the map and wait for the first load (and its catch-up) to finish. */
    async function loadSizedMap(test) {
        test.bounds = [
            [1, 2],
            [3, 4],
        ];
        await render(hbs`<Map::LeafletLiveMap />`);
        test.google.onLoad({ target: leafletMap(test, { width: 400, height: 300 }) });
        test.livemap.liveViewportReloadDebounceMs = 0;
        await settled();
    }

    test('a map without a size waits for one, then loads once for the area it shows', async function (assert) {
        this.bounds = [
            [1, 2],
            [3, 4],
        ];
        await render(hbs`<Map::LeafletLiveMap />`);
        const map = leafletMap(this);
        this.google.onLoad({ target: map });
        this.livemap.liveViewportReloadDebounceMs = 0;

        await new Promise((resolve) => setTimeout(resolve, 50));
        assert.deepEqual(this.requests, [], 'nothing loads while the container has no size');

        // A move while it waits is held back: the first load reads the bounds itself.
        this.livemap.reloadResourcesInViewport.perform();

        this.container.style.width = '400px';
        this.container.style.height = '300px';
        await waitUntil(() => this.requests.length >= 4);
        await settled();

        const params = { bounds: [1, 2, 3, 4], limit: LIMIT };
        assert.deepEqual(
            this.requests,
            [
                ['routes', {}],
                ['vehicles', params],
                ['drivers', { ...params, compact: 1 }],
                ['places', params],
            ],
            'one load, bounded by the sized map; the held-back move did not load again'
        );
        assert.strictEqual(this.invalidated, 1, 'Leaflet is told the container has a size now');
    });

    test('a move inside the last complete load reloads nothing; leaving it reloads', async function (assert) {
        await loadSizedMap(this);
        const loaded = this.requests.length;

        this.bounds = [
            [1.5, 2.5],
            [2.5, 3.5],
        ];
        this.google.onViewportChanged();
        await settled();
        assert.deepEqual(this.live(loaded), [], 'inside the loaded area');

        this.bounds = [
            [0, 0],
            [5, 5],
        ];
        this.google.onViewportChanged();
        await settled();
        const params = { bounds: [0, 0, 5, 5], limit: LIMIT };
        assert.deepEqual(this.live(loaded), [
            ['vehicles', params],
            ['drivers', { ...params, compact: 1 }],
            ['places', params],
        ]);

        this.bounds = [
            [1, 1],
            [4, 4],
        ];
        this.google.onViewportChanged();
        await settled();
        assert.strictEqual(this.live(loaded).length, 3, 'inside the wider area loaded since');
    });

    test('a map an order is about to move loads once, where the order puts it', async function (assert) {
        let moved;
        const mapManager = this.owner.lookup('service:map-manager');
        this.owner.lookup('service:map-settings').fitMapToVehicles = true;
        mapManager.isMoveExpected = true;
        mapManager.whenMoved = () => new Promise((resolve) => (moved = resolve));
        this.bounds = [
            [1, 2],
            [3, 4],
        ];
        await render(hbs`<Map::LeafletLiveMap />`);
        this.google.onLoad({ target: leafletMap(this, { width: 400, height: 300 }) });
        this.livemap.liveViewportReloadDebounceMs = 0;
        await waitUntil(() => moved);
        assert.deepEqual(this.requests, [], 'neither the fit to the vehicles nor the area it starts on');

        this.bounds = [
            [5, 6],
            [7, 8],
        ];
        this.google.onViewportChanged();
        moved();
        await settled();
        assert.deepEqual(
            this.live().map(([path, { bounds }]) => [path, bounds]),
            [
                ['vehicles', [5, 6, 7, 8]],
                ['drivers', [5, 6, 7, 8]],
                ['places', [5, 6, 7, 8]],
            ]
        );
    });

    test('a load cut off at the limit, or another test-mode revision, loads again', async function (assert) {
        this.response = (url) => (url.endsWith('/vehicles') ? new Array(LIMIT).fill({}) : []);
        await loadSizedMap(this);
        const loaded = this.requests.length;

        this.google.onViewportChanged();
        await settled();
        assert.strictEqual(this.live(loaded).length, 3, 'the same area reloads: the limit may have hidden records');

        this.response = () => [];
        this.google.onViewportChanged();
        await settled();
        assert.strictEqual(this.live(loaded).length, 6, 'reloaded once more, now complete');

        this.google.onViewportChanged();
        await settled();
        assert.strictEqual(this.live(loaded).length, 6, 'complete: nothing to reload');

        this.sandbox().revision = 1;
        this.google.onViewportChanged();
        await settled();
        assert.strictEqual(this.live(loaded).length, 9, 'test mode switched: the records are not the ones loaded');
    });

    test('a Google map loads at its first idle with bounds', async function (assert) {
        await render(hbs`<Map::LeafletLiveMap />`);
        const idle = [];
        let removed = 0;
        this.google.onLoad({
            target: {
                addListener: (event, callback) => {
                    assert.strictEqual(event, 'idle');
                    idle.push(callback);
                    return { remove: () => removed++ };
                },
                getBounds: () => this.bounds,
            },
        });

        await new Promise((resolve) => setTimeout(resolve, 20));
        assert.deepEqual(this.requests, [], 'no bounds yet');

        this.bounds = [
            [1, 1],
            [1, 1],
        ];
        idle[0]();
        await new Promise((resolve) => setTimeout(resolve, 20));
        assert.deepEqual(this.requests, [], 'a point is not an area');

        this.bounds = [
            [1, 2],
            [3, 4],
        ];
        idle[0]();
        await waitUntil(() => this.requests.length >= 4);
        await settled();
        assert.deepEqual(this.live(), [
            ['vehicles', { bounds: [1, 2, 3, 4], limit: LIMIT }],
            ['drivers', { bounds: [1, 2, 3, 4], limit: LIMIT, compact: 1 }],
            ['places', { bounds: [1, 2, 3, 4], limit: LIMIT }],
        ]);
        assert.strictEqual(removed, 1, 'the idle listener is removed');
    });

    test('a Google map that never settles loads unbounded after the wait', async function (assert) {
        await render(hbs`<Map::LeafletLiveMap />`);
        this.google.onLoad({
            target: {
                addListener: () => ({ remove() {} }),
                getBounds: () => null,
            },
        });
        // Set before the wait starts: the load first fits the map (a task hop), then waits for bounds.
        this.livemap.liveViewportBoundsWaitMs = 30;

        await waitUntil(() => this.requests.length >= 4, { timeout: 2000 });
        await settled();
        assert.deepEqual(this.live(), [
            ['vehicles', { limit: LIMIT }],
            ['drivers', { limit: LIMIT, compact: 1 }],
            ['places', { limit: LIMIT }],
        ]);
    });

    test('a marker leaving the map, or the map going, releases its record', async function (assert) {
        this.show = true;
        await render(hbs`{{#if this.show}}<Map::LeafletLiveMap />{{/if}}`);
        const store = this.owner.lookup('service:store');
        const [d1, d2] = ['d1', 'd2'].map((id) => store.push({ data: { id, type: 'driver', attributes: {} } }));
        const v1 = store.push({ data: { id: 'v1', type: 'vehicle', attributes: {} } });
        const markerA = { name: 'A' };
        const markerB = { name: 'B' };
        const markerC = { name: 'C' };

        this.google.onDriverAdded(d1, { target: markerA });
        this.google.onVehicleAdded(v1, { target: markerB });
        this.google.onDriverAdded(d2, { target: markerC });
        assert.deepEqual(this.tracker, [
            ['track', 'd1', 'A'],
            ['track', 'v1', 'B'],
            ['track', 'd2', 'C'],
        ]);

        this.tracker = [];
        this.google.onLoad({
            target: {
                addListener: () => ({ remove() {} }),
                getBounds: () => [
                    [1, 2],
                    [3, 4],
                ],
            },
        });
        await settled();
        this.livemap.onTrackedMarkerDestroyed({ target: markerA });
        this.livemap.onTrackedMarkerDestroyed({ target: markerA });
        assert.deepEqual(this.tracker, [['untrack', 'd1', 'A']], 'a destroyed marker releases its record once');

        this.tracker = [];
        this.google.onMarkerRemoved('v1');
        assert.deepEqual(this.tracker, [['untrack', 'v1', 'B']], 'the Google map dropping a marker releases it');

        this.tracker = [];
        this.google.onDriverAdded(d1, { target: markerC });
        assert.deepEqual(
            this.tracker,
            [
                ['untrack', 'd2', 'C'],
                ['track', 'd1', 'C'],
            ],
            'a marker reused for another record lets the first go'
        );

        this.tracker = [];
        this.set('show', false);
        await settled();
        assert.deepEqual(this.tracker, [['untrack', 'd1', 'C']], 'the map going releases what it still tracks');
    });

    test("a Leaflet marker's card opens by resting on it and by a click", async function (assert) {
        // The console serves Leaflet's Draw and contextmenu plugins; here they only have to look loaded.
        const { L } = window;
        const plugins = [
            [L, 'Edit', { Marker: {}, Poly: {} }],
            [L.Control, 'Draw', {}],
            [L.Map, 'ContextMenu', {}],
        ].map(([on, name, value]) => {
            const before = on[name];
            on[name] = value;
            return () => (before === undefined ? delete on[name] : (on[name] = before));
        });
        this.restorePlugins = () => plugins.forEach((restore) => restore());
        registerTrackingMarker(this.owner);

        this.owner.lookup('service:map-settings').isGoogleMaps = false;
        this.owner.lookup('service:map-manager').markerBox = () => null;
        const store = this.owner.lookup('service:store');
        const location = { type: 'Point', coordinates: [103.8, 1.3] };
        const picture = 'data:image/gif;base64,R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==';
        const records = {};
        for (const type of ['driver', 'vehicle', 'place']) {
            records[`${type}s`] = store.push({ data: { id: `${type}-1`, type, attributes: { location, avatar_url: picture, vehicle_avatar: picture } } });
        }
        this.response = (url) => {
            const record = records[url.split('/').pop()];
            return record ? [record] : [];
        };
        this.layers = {};
        this.added = (record, { target }) => (this.layers[record.id] = target);

        await render(hbs`<Map::LeafletLiveMap @onDriverAdded={{this.added}} @onVehicleAdded={{this.added}} @onPlaceAdded={{this.added}} />`);
        await waitUntil(() => this.livemap, { timeout: 10000 });
        // The map waits for a size before it loads.
        Object.assign(this.livemap.map.getContainer().style, { width: '400px', height: '300px' });
        await waitUntil(() => Object.keys(this.layers).length === 3, { timeout: 10000 });

        const { markerCards } = this.livemap;
        // ember-leaflet hands events on a moment later; what never comes is left to the assertions.
        const seen = (what) => waitUntil(what, { timeout: 3000 }).catch(() => {});
        for (const id of ['driver-1', 'vehicle-1', 'place-1']) {
            const layer = this.layers[id];
            const event = { latlng: layer.getLatLng(), originalEvent: new MouseEvent('mouseover') };

            layer.fire('mouseover', event);
            await seen(() => markerCards.hovered);
            assert.strictEqual(markerCards.hovered?.entry.id, id, `${id} is named at once`);
            assert.notOk(markerCards.hovered?.at, `${id} stands at its marker, not at the pointer`);
            await seen(() => markerCards.open);
            assert.strictEqual(markerCards.open?.entry.id, id, `resting on ${id} opens its card`);
            assert.false(markerCards.isPinned, 'and it closes when the pointer leaves');
            markerCards.close();

            layer.fire('click', event);
            await seen(() => markerCards.open);
            assert.strictEqual(markerCards.open?.entry.id, id, `a click on ${id} opens its card`);
            assert.notOk(markerCards.open?.at, 'at its marker');
            assert.true(markerCards.isPinned, 'and it stays');
            markerCards.close();
        }
    });
});
