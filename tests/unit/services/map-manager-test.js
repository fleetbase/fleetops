import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import Service from '@ember/service';
import { settled } from '@ember/test-helpers';
import { centerPlacing } from '@fleetbase/fleetops-engine/utils/map-in-view';

module('Unit | Service | map-manager', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        class MapSettingsStubService extends Service {
            mapProvider = 'google';
            googleMapsApiKey = 'abc123';
            googleMapsMapId = 'map-123';
            googleMapsMapType = 'satellite';
            showGoogleMapsTrafficLayer = true;
            showGoogleMapsTransitLayer = true;
        }

        class LeafletContextmenuManagerStubService extends Service {
            getRegistry() {
                return null;
            }
        }

        class NotificationsStubService extends Service {
            info() {}
        }

        class RouteEngineStubService extends Service {
            getDisplayEngine() {
                return 'google';
            }

            async compute(name, waypoints) {
                return {
                    engine: name,
                    waypoints,
                    coordinates: waypoints,
                    bounds: [waypoints[0], waypoints[waypoints.length - 1]],
                    summary: {
                        totalDistance: 1000,
                        totalTime: 60,
                    },
                    raw: { ok: true },
                };
            }
        }

        class GoogleAdapterStubService extends Service {
            lastDrawControlConfig = null;
            lastRoute = null;
            lastViewSettings = null;

            initializeMap(_element, options = {}) {
                return { provider: 'google', options };
            }

            applyViewSettings(options = {}) {
                this.lastViewSettings = options;
                return options;
            }

            destroyMap() {}

            addRoutingControl(route, options = {}) {
                this.lastRoute = { route, options };
                return { id: 'route:1', route, tag: options.tag ?? null };
            }

            panTo() {
                return true;
            }

            showDrawControl(config = {}) {
                this.lastDrawControlConfig = config;
                return config;
            }
        }

        class LeafletAdapterStubService extends Service {
            initializeMap(_element, options = {}) {
                return { provider: 'leaflet', options };
            }

            destroyMap() {}
        }

        this.owner.register('service:map-settings', MapSettingsStubService);
        this.owner.register('service:leaflet-contextmenu-manager', LeafletContextmenuManagerStubService);
        this.owner.register('service:notifications', NotificationsStubService);
        this.owner.register('service:route-engine', RouteEngineStubService);
        this.owner.register('service:map-adapter/google', GoogleAdapterStubService);
        this.owner.register('service:map-adapter/leaflet', LeafletAdapterStubService);
    });

    test('it resolves provider from runtime settings', function (assert) {
        const service = this.owner.lookup('service:map-manager');
        service.setActiveProvider(service.getConfiguredProvider());

        assert.strictEqual(service.providerName, 'google');
        assert.true(service.isGoogleMaps);
    });

    test('it falls back to leaflet when provider is invalid', function (assert) {
        const mapSettings = this.owner.lookup('service:map-settings');
        mapSettings.mapProvider = 'missing';

        const service = this.owner.lookup('service:map-manager');
        service.setActiveProvider(service.getConfiguredProvider());

        assert.strictEqual(service.providerName, 'leaflet');
        assert.ok(service.adapter, 'adapter was resolved');
    });

    test('it delegates initialization with runtime api key', async function (assert) {
        const service = this.owner.lookup('service:map-manager');
        service.setActiveProvider('google');

        const map = await service.initializeMap(document.createElement('div'));

        assert.strictEqual(map.provider, 'google');
        assert.strictEqual(map.options.apiKey, 'abc123');
        assert.strictEqual(map.options.mapId, 'map-123');
        assert.strictEqual(map.options.mapTypeId, 'satellite');
        assert.true(map.options.showTrafficLayer);
        assert.true(map.options.showTransitLayer);
    });

    test('it applies google view settings to an active adapter', function (assert) {
        const service = this.owner.lookup('service:map-manager');
        service.setActiveProvider('google');

        const result = service.applyViewSettingsFromSettings();

        assert.deepEqual(result, {
            mapTypeId: 'satellite',
            showTrafficLayer: true,
            showTransitLayer: true,
        });
        assert.deepEqual(service.adapter.lastViewSettings, result);
    });

    test('it delegates draw control config to the active adapter', function (assert) {
        const service = this.owner.lookup('service:map-manager');
        service.setActiveProvider('google');

        const config = { tools: ['polygon', 'circle'], allowEdit: true, allowDelete: true };
        service.showDrawControl(config);

        assert.deepEqual(service.adapter.lastDrawControlConfig, config);
    });

    test('it computes and renders routing controls through the active adapter', async function (assert) {
        const service = this.owner.lookup('service:map-manager');
        service.setActiveProvider('google');
        service.setMapInstance({ id: 'map' });

        const handle = await service.addRoutingControl(
            [
                [1, 2],
                [3, 4],
            ],
            { tag: 'test-route', position: false }
        );

        assert.strictEqual(handle.id, 'route:1');
        assert.strictEqual(service.adapter.lastRoute.route.engine, 'google');
        assert.strictEqual(service.adapter.lastRoute.options.tag, 'test-route');
    });

    module('showInView', function (hooks) {
        let fixture;
        let flights;
        let moveend;

        const place = (className, [left, top, width, height]) => {
            const element = document.createElement('div');
            element.className = className;
            element.style.cssText = `position: fixed; left: ${left}px; top: ${top}px; width: ${width}px; height: ${height}px;`;
            fixture.appendChild(element);
            return element;
        };

        hooks.beforeEach(function () {
            fixture = document.createElement('div');
            document.body.appendChild(fixture);
            const canvas = place('fb-canvas', [0, 0, 0, 0]);
            canvas.style.setProperty('--fb-inset-left', '72px');
            canvas.style.setProperty('--fb-inset-top', '64px');
            canvas.style.setProperty('--fb-inset-right', '12px');
            canvas.style.setProperty('--fb-inset-bottom', '80px');
            place('fleetops-backdrop-live-map-inner', [0, 0, 1000, 800]);

            flights = [];
            moveend = null;
            this.service = this.owner.lookup('service:map-manager');
            this.service.getZoom = () => 14;
            this.service.flyTo = (...args) => flights.push(args);
            this.service.once = (event, handler) => {
                moveend = handler;
            };
        });

        hooks.afterEach(function () {
            fixture.remove();
            document.querySelectorAll('.fleetops-map-locate-pulse').forEach((element) => element.remove());
        });

        test('a record is flown to the middle of the map the windows leave in view, and ringed there', async function (assert) {
            const window = place('fb-window', [72, 64, 400, 656]);
            fixture.querySelector('.fb-canvas').appendChild(window);
            const driver = { location: { coordinates: [103.8198, 1.3521] } };

            assert.true(this.service.showInView(driver));

            // The map is 72..988 by 64..720 inside its insets, the window covers 72..472: the
            // stretch right of it is centred at 730, 392, 230 px right of and 8 above the map's middle.
            const expected = centerPlacing({ lat: 1.3521, lng: 103.8198 }, 16, 230, -8);
            assert.strictEqual(flights.length, 1, 'one move');
            assert.strictEqual(flights[0][0].toFixed(9), expected.lat.toFixed(9));
            assert.strictEqual(flights[0][1].toFixed(9), expected.lng.toFixed(9));
            assert.strictEqual(flights[0][2], 16, 'at street level');

            assert.dom('.fleetops-map-locate-pulse', document.body).doesNotExist('the ring waits for the map');
            moveend();
            await settled();
            assert.dom('.fleetops-map-locate-pulse', document.body).exists({ count: 1 }).hasStyle({ left: '730px', top: '392px' });

            moveend();
            await settled();
            assert.dom('.fleetops-map-locate-pulse', document.body).exists({ count: 1 }, 'once');
        });

        test('a closer view is kept, and the ring comes even if the map never reports the move', async function (assert) {
            const done = assert.async();
            this.service.getZoom = () => 18;
            assert.true(this.service.showInView({ latitude: 1.3, longitude: 103.8 }));
            assert.strictEqual(flights[0][2], 18);
            setTimeout(() => {
                assert.dom('.fleetops-map-locate-pulse', document.body).exists();
                done();
            }, 1300);
        });

        test('it answers false, and moves nothing, when the record cannot be shown on the map behind', function (assert) {
            assert.false(this.service.showInView({}), 'no point');
            assert.false(this.service.showInView(null));

            const maximized = place('fb-window', [72, 64, 916, 656]);
            fixture.querySelector('.fb-canvas').appendChild(maximized);
            assert.false(this.service.showInView({ latitude: 1.3, longitude: 103.8 }), 'a maximized window leaves no room');
            maximized.remove();

            this.service.getZoom = () => undefined;
            assert.false(this.service.showInView({ latitude: 1.3, longitude: 103.8 }), 'no map yet');
            this.service.getZoom = () => 14;

            fixture.querySelector('.fleetops-backdrop-live-map-inner').remove();
            assert.false(this.service.showInView({ latitude: 1.3, longitude: 103.8 }), 'no map behind the windows');

            place('fleetops-backdrop-live-map-inner', [0, 0, 1000, 800]);
            fixture.querySelector('.fb-canvas').remove();
            assert.false(this.service.showInView({ latitude: 1.3, longitude: 103.8 }), 'not the canvas');

            assert.deepEqual(flights, []);
        });

        test('insets the canvas does not set fall back to its defaults', function (assert) {
            const canvas = fixture.querySelector('.fb-canvas');
            ['--fb-inset-left', '--fb-inset-top', '--fb-inset-right', '--fb-inset-bottom'].forEach((name) => canvas.style.removeProperty(name));
            assert.true(this.service.showInView({ latitude: 1.3, longitude: 103.8 }));
            const expected = centerPlacing({ lat: 1.3, lng: 103.8 }, 16, (72 + 988) / 2 - 500, (64 + 720) / 2 - 400);
            assert.strictEqual(flights[0][1].toFixed(9), expected.lng.toFixed(9));
        });
    });

    test('whenMoved waits for the moves expected and for the map to stand still', async function (assert) {
        const service = this.owner.lookup('service:map-manager');
        let standsStill;
        service.once = (event, callback) => (standsStill = callback);

        await service.whenMoved();
        assert.notOk(standsStill, 'nothing expected: no wait');

        const moved = service.expectMove();
        assert.true(service.isMoveExpected);
        let done = false;
        const wait = service.whenMoved().then(() => (done = true));
        await new Promise((resolve) => setTimeout(resolve, 10));
        assert.false(done);

        moved();
        await new Promise((resolve) => setTimeout(resolve, 10));
        assert.false(service.isMoveExpected);
        assert.false(done, 'moved, still moving');
        standsStill();
        await wait;

        service.expectMove(5);
        await service.whenMoved(5);
        assert.false(service.isMoveExpected, 'a move that never came is given up on');
    });
});
