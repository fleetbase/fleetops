import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import Service from '@ember/service';
import { cleanViewOverride, forgetViewOverride, VIEW_OVERRIDE_KEY } from '@fleetbase/fleetops-engine/services/map-settings';

module('Unit | Service | map-settings', function (hooks) {
    setupTest(hooks);

    test('it loads server-backed settings', async function (assert) {
        class FetchStubService extends Service {
            get() {
                return Promise.resolve({
                    mapProvider: 'google',
                    googleMapsApiKey: 'abc123',
                    googleMapsMapType: 'satellite',
                    showGoogleMapsTrafficLayer: true,
                    showGoogleMapsTransitLayer: true,
                });
            }
        }

        this.owner.register('service:fetch', FetchStubService);

        const service = this.owner.lookup('service:map-settings');
        const settings = await service.load();

        assert.strictEqual(settings.mapProvider, 'google');
        assert.strictEqual(service.googleMapsApiKey, 'abc123');
        assert.strictEqual(service.googleMapsMapType, 'satellite');
        assert.true(service.showGoogleMapsTrafficLayer);
        assert.true(service.showGoogleMapsTransitLayer);
        assert.true(service.isGoogleMaps);
    });

    test('it falls back safely when loading fails', async function (assert) {
        class FetchStubService extends Service {
            get() {
                return Promise.reject(new Error('failed'));
            }
        }

        this.owner.register('service:fetch', FetchStubService);

        const service = this.owner.lookup('service:map-settings');
        const settings = await service.load();

        assert.strictEqual(settings.mapProvider, 'leaflet');
        assert.strictEqual(service.googleMapsApiKey, '');
        assert.strictEqual(service.googleMapsMapType, 'roadmap');
        assert.false(service.showGoogleMapsTrafficLayer);
        assert.false(service.showGoogleMapsTransitLayer);
        assert.false(service.isGoogleMaps);
    });

    test('it applies google view layer defaults when values are omitted', function (assert) {
        this.owner.register('service:fetch', class extends Service {});
        const service = this.owner.lookup('service:map-settings');
        const settings = service.applySettings({ mapProvider: 'google' });

        assert.strictEqual(settings.googleMapsMapType, 'roadmap');
        assert.false(service.showGoogleMapsTrafficLayer);
        assert.false(service.showGoogleMapsTransitLayer);
    });

    test('it exposes no default map view until the company sets one', function (assert) {
        this.owner.register('service:fetch', class extends Service {});
        const service = this.owner.lookup('service:map-settings');
        service.applySettings({});

        assert.strictEqual(service.defaultMapCenter, null);
        assert.strictEqual(service.companyCountryCenter, null);
        assert.false(service.fitMapToVehicles);
    });

    test('it exposes the company default map view and country centre', function (assert) {
        this.owner.register('service:fetch', class extends Service {});
        const service = this.owner.lookup('service:map-settings');
        service.applySettings({
            defaultMapLatitude: -33.86,
            defaultMapLongitude: 151.2,
            defaultMapZoom: 10,
            fitMapToVehicles: true,
            companyMapCenter: { country: 'AU', latitude: -25.58, longitude: 134.5 },
        });

        assert.deepEqual(service.defaultMapCenter, { latitude: -33.86, longitude: 151.2, zoom: 10 });
        assert.deepEqual(service.companyCountryCenter, { latitude: -25.58, longitude: 134.5, zoom: 4 });
        assert.true(service.fitMapToVehicles);
    });

    test('the map theme and the tile source', function (assert) {
        const service = this.owner.lookup('service:map-settings');
        const theme = document.body.dataset.theme;

        assert.strictEqual(service.mapTheme, 'auto', 'follows the console by default');

        service.applySettings({ mapTheme: 'bogus' });
        assert.strictEqual(service.mapTheme, 'auto');

        service.applySettings({ mapTheme: 'dark', leafletTilePreset: 'stadia', stadiaApiKey: 'k', leafletTileUrl: '', leafletDarkTileUrl: '' });
        assert.strictEqual(service.mapTheme, 'dark');
        assert.strictEqual(service.resolvedMapTheme, 'dark');
        assert.deepEqual(service.tileSource, {
            leafletTilePreset: 'stadia',
            stadiaApiKey: 'k',
            maptilerApiKey: '',
            leafletTileUrl: '',
            leafletDarkTileUrl: '',
            mapTheme: 'dark',
        });

        service.applySettings({ mapTheme: 'auto' });
        document.body.dataset.theme = 'light';
        assert.strictEqual(service.resolvedMapTheme, 'light', 'auto resolves to the console theme');
        document.body.dataset.theme = theme;
    });
});

module("Unit | Service | map-settings › the user's own map style", function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        forgetViewOverride();
        const store = (this.store = new Map());
        this.owner.register(
            'service:app-cache',
            class extends Service {
                get(key, fallback = null) {
                    return store.has(key) ? store.get(key) : fallback;
                }
                set(key, value) {
                    store.set(key, value);
                }
            }
        );
    });

    hooks.afterEach(function () {
        forgetViewOverride();
    });

    test('cleanViewOverride keeps only what a user may set', function (assert) {
        assert.strictEqual(cleanViewOverride(null), null);
        assert.strictEqual(cleanViewOverride('dark'), null);
        assert.strictEqual(cleanViewOverride({ mapTheme: 'sepia', mapProvider: 'bing', leafletTilePreset: 'esri', stadiaApiKey: 'mine' }), null);
        assert.deepEqual(cleanViewOverride({ mapTheme: 'dark', mapProvider: 'google', leafletTilePreset: 'custom', leafletTileUrl: ' https://x/{z}/{x}/{y} ', leafletDarkTileUrl: 7 }), {
            mapTheme: 'dark',
            mapProvider: 'google',
            leafletTilePreset: 'custom',
            leafletTileUrl: 'https://x/{z}/{x}/{y}',
        });
    });

    test('it is kept for the user, shared by every instance, and read back after a reload', function (assert) {
        const service = this.owner.lookup('service:map-settings');
        service.applySettings({ mapProvider: 'leaflet', mapTheme: 'auto' });
        service.setViewOverride({ mapTheme: 'dark' });

        assert.deepEqual(this.store.get(VIEW_OVERRIDE_KEY), { mapTheme: 'dark' });
        assert.true(service.hasViewOverride);
        assert.strictEqual(service.mapTheme, 'dark');

        const other = this.owner.factoryFor('service:map-settings').create();
        assert.strictEqual(other.mapTheme, 'dark', "the console's instance sees it too");

        forgetViewOverride();
        const reloaded = this.owner.factoryFor('service:map-settings').create();
        assert.deepEqual(reloaded.viewOverride, { mapTheme: 'dark' }, 'read back from the app cache');

        reloaded.resetViewOverride();
        assert.false(service.hasViewOverride);
        assert.strictEqual(service.mapTheme, 'auto');
    });

    test("Google Maps only with the company's key", function (assert) {
        const service = this.owner.lookup('service:map-settings');
        service.setViewOverride({ mapProvider: 'google' });
        assert.strictEqual(service.mapProvider, 'leaflet', 'no key: Leaflet');

        service.applySettings({ googleMapsApiKey: 'g' });
        assert.strictEqual(service.mapProvider, 'google');
        assert.true(service.isGoogleMaps);
    });

    test("the company's look is kept where the user set nothing", function (assert) {
        const service = this.owner.lookup('service:map-settings');
        service.applySettings({ leafletTilePreset: 'custom', leafletTileUrl: 'https://c/{z}/{x}/{y}', leafletDarkTileUrl: 'https://c/d/{z}/{x}/{y}', mapTheme: 'light' });

        assert.deepEqual(service.companyView, { mapProvider: 'leaflet', mapTheme: 'light', leafletTilePreset: 'custom' });
        service.setViewOverride({ leafletTilePreset: 'custom', mapTheme: 'light' });
        assert.strictEqual(service.viewOverride, null, "the company's own choices are no override");

        service.setViewOverride({ leafletDarkTileUrl: 'https://mine/d/{z}/{x}/{y}' });
        assert.strictEqual(service.tileSource.leafletTileUrl, 'https://c/{z}/{x}/{y}', "the company's light tiles");
        assert.strictEqual(service.tileSource.leafletDarkTileUrl, 'https://mine/d/{z}/{x}/{y}', 'my dark ones');
        assert.strictEqual(service.leafletDarkTileUrl, 'https://mine/d/{z}/{x}/{y}');

        service.setViewOverride({ leafletDarkTileUrl: '' });
        assert.strictEqual(service.viewOverride, null, 'emptied: back to the company');
    });
});

module('Unit | Service | map-settings › an app cache it cannot read', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        forgetViewOverride();
        this.owner.register(
            'service:app-cache',
            class extends Service {
                get() {
                    throw new Error('no user yet');
                }
            }
        );
    });

    hooks.afterEach(function () {
        forgetViewOverride();
    });

    test('means no override', function (assert) {
        assert.strictEqual(this.owner.lookup('service:map-settings').viewOverride, null);
    });
});
