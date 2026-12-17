import Service from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, click, findAll, fillIn } from '@ember/test-helpers';
import { forgetViewOverride, VIEW_OVERRIDE_KEY } from '@fleetbase/fleetops-engine/services/map-settings';
import { hbs } from 'ember-cli-htmlbars';

class AbilitiesStub extends Service {
    allowed = true;
    can() {
        return this.allowed;
    }
    cannot() {
        return !this.allowed;
    }
}

class GeofenceStub extends Service {
    @tracked hiddenIds = [];
    drawing = null;
    calls = [];
    isHidden(model) {
        return this.hiddenIds.includes(model.id);
    }
    record(name, model) {
        this.calls.push([name, model?.id ?? null]);
    }
    focusServiceArea = (model) => this.record('focusServiceArea', model);
    focusZone = (model) => this.record('focusZone', model);
    createServiceArea = () => this.record('createServiceArea');
    createZone = (model) => this.record('createZone', model);
    toggleServiceAreaVisibility = (model) => this.record('toggleServiceAreaVisibility', model);
    toggleZoneVisibility = (model) => this.record('toggleZoneVisibility', model);
    editServiceAreaDetails = (model) => this.record('editServiceAreaDetails', model);
    editZoneDetails = (model) => this.record('editZoneDetails', model);
    editServiceArea = (model) => this.record('editServiceArea', model);
    editZone = (model) => this.record('editZone', model);
    deleteServiceArea = (model) => this.record('deleteServiceArea', model);
    deleteZone = (model) => this.record('deleteZone', model);
}

class MapLayersStub extends Service {
    isDefault = true;
    autohideControls = false;
    state = {
        drivers: { visible: true, filter: 'all' },
        vehicles: { visible: true, filter: 'all' },
        places: { visible: true, filter: 'all' },
    };
    countOf() {
        return 0;
    }
    toggle() {}
    setFilter() {}
    reset() {}
    setAutohideControls() {}
}

module('Integration | Component | map/layers-panel (Q1)', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:abilities', AbilitiesStub);
        this.owner.register('service:geofence', GeofenceStub);
        this.owner.register('service:map-layers', MapLayersStub);
        this.owner.lookup('service:intl').setLocale(['en-us']);
        this.owner.register(
            'service:service-area-actions',
            class extends Service {
                serviceAreas = [{ id: 'sa1', name: 'Central', zones: [{ id: 'z1', name: 'Orchard', status: 'active' }] }];
            }
        );
        this.geofence = this.owner.lookup('service:geofence');
        this.closed = 0;
        this.onClose = () => this.closed++;
    });

    test('+ Area closes Layers and draws a service area', async function (assert) {
        await render(hbs`<Map::LayersPanel @onClose={{this.onClose}} />`);

        await click('[data-test-layers-add-area]');

        assert.strictEqual(this.closed, 1);
        assert.deepEqual(this.geofence.calls, [['createServiceArea', null]]);
    });

    test('without permission there is no + Area, and the ⋯ menu offers nothing it cannot do', async function (assert) {
        this.owner.lookup('service:abilities').allowed = false;
        await render(hbs`<Map::LayersPanel @onClose={{this.onClose}} />`);

        assert.dom('[data-test-layers-add-area]').doesNotExist();
        await click('[data-test-layers-area-menu]');
        assert.dom('[data-test-service-areas-action]').doesNotExist();
    });

    test('each row has the ⋯ menu; what works on the map closes Layers, a dialog leaves it open', async function (assert) {
        await render(hbs`<Map::LayersPanel @onClose={{this.onClose}} />`);

        assert.strictEqual(findAll('[data-test-layers-area-menu]').length, 2, 'the area and its zone');

        await click('[data-test-layers-area-menu]');
        assert.dom('[data-test-service-areas-actions]').exists();
        assert.deepEqual(
            findAll('[data-test-service-areas-action]').map((el) => el.dataset.testServiceAreasAction),
            ['edit', 'boundary', 'zone', 'delete']
        );
        assert.dom('[data-test-layers-area-menu]').hasAttribute('aria-expanded', 'true');

        await click('[data-test-service-areas-action="edit"]');
        assert.strictEqual(this.closed, 0, 'Edit details opens a dialog over Layers');
        assert.dom('[data-test-service-areas-actions]').doesNotExist();

        await click('[data-test-layers-area-menu]');
        await click('[data-test-service-areas-action="boundary"]');
        assert.strictEqual(this.closed, 1, 'a boundary edit needs the map');

        await click(findAll('[data-test-layers-area-menu]')[1]);
        await click('[data-test-service-areas-action="delete"]');
        assert.strictEqual(this.closed, 1, 'deleting asks first, over Layers');

        await click('[data-test-layers-area-menu]');
        await click('[data-test-service-areas-action="zone"]');
        assert.strictEqual(this.closed, 2, 'drawing a zone needs the map');

        assert.deepEqual(this.geofence.calls, [
            ['editServiceAreaDetails', 'sa1'],
            ['editServiceArea', 'sa1'],
            ['deleteZone', 'z1'],
            ['createZone', 'sa1'],
        ]);
    });

    test('its ⋯ toggles the menu, which is not inside the scrolling body', async function (assert) {
        await render(hbs`<Map::LayersPanel @onClose={{this.onClose}} />`);

        await click('[data-test-layers-area-menu]');
        assert.dom('.fleetops-layers-panel-body [data-test-service-areas-actions]').doesNotExist();
        assert.dom('[data-test-layers-panel] > [data-test-service-areas-actions]').exists();

        await click('[data-test-layers-area-menu]');
        assert.dom('[data-test-service-areas-actions]').doesNotExist();
    });
});

class AppCacheStub extends Service {
    store = new Map();
    get(key, fallback = null) {
        return this.store.has(key) ? this.store.get(key) : fallback;
    }
    set(key, value) {
        this.store.set(key, value);
    }
}

module('Integration | Component | map/layers-panel › map style', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        forgetViewOverride();
        this.owner.register('service:abilities', AbilitiesStub);
        this.owner.register('service:geofence', GeofenceStub);
        this.owner.register('service:map-layers', MapLayersStub);
        this.owner.register('service:app-cache', AppCacheStub);
        this.owner.register(
            'service:service-area-actions',
            class extends Service {
                serviceAreas = [];
            }
        );
        this.owner.lookup('service:intl').setLocale(['en-us']);
        this.appCache = this.owner.lookup('service:app-cache');
        this.mapSettings = this.owner.lookup('service:map-settings');
    });

    hooks.afterEach(function () {
        forgetViewOverride();
    });

    const pressed = (attribute) => findAll(`[${attribute}][aria-pressed="true"]`).map((button) => button.getAttribute(attribute));

    test("the user's theme goes over the company's until they go back to it", async function (assert) {
        this.mapSettings.applySettings({ mapTheme: 'light' });
        await render(hbs`<Map::LayersPanel />`);

        assert.deepEqual(pressed('data-test-layers-theme'), ['light'], "the company's theme");
        assert.dom('[data-test-layers-map-style-reset]').doesNotExist();
        assert.dom('[data-test-layers-row="provider"]').doesNotExist('no Google Maps without a key');
        assert.deepEqual(
            findAll('[data-test-layers-tiles]').map((button) => button.getAttribute('data-test-layers-tiles')),
            ['osm', 'custom'],
            "Stadia Maps and MapTiler need the company's keys"
        );

        await click('[data-test-layers-theme="dark"]');
        assert.deepEqual(pressed('data-test-layers-theme'), ['dark']);
        assert.strictEqual(this.mapSettings.resolvedMapTheme, 'dark', 'the maps go dark');
        assert.deepEqual(this.appCache.get(VIEW_OVERRIDE_KEY), { mapTheme: 'dark' }, 'kept for this user');
        assert.strictEqual(this.mapSettings.settings.mapTheme, 'light', "the company's setting is untouched");

        await click('[data-test-layers-map-style-reset]');
        assert.deepEqual(pressed('data-test-layers-theme'), ['light']);
        assert.strictEqual(this.appCache.get(VIEW_OVERRIDE_KEY), null);
        assert.dom('[data-test-layers-map-style-reset]').doesNotExist();

        await click('[data-test-layers-theme="dark"]');
        await click('[data-test-layers-theme="light"]');
        assert.dom('[data-test-layers-map-style-reset]').doesNotExist("choosing the company's theme again is no override");
    });

    test('the provider and the tiles the company has keys for', async function (assert) {
        this.mapSettings.applySettings({ googleMapsApiKey: 'g', stadiaApiKey: 's', maptilerApiKey: 'm' });
        await render(hbs`<Map::LayersPanel />`);

        assert.deepEqual(pressed('data-test-layers-provider'), ['leaflet']);
        assert.deepEqual(
            findAll('[data-test-layers-tiles]').map((button) => button.getAttribute('data-test-layers-tiles')),
            ['osm', 'stadia', 'maptiler', 'custom']
        );

        await click('[data-test-layers-tiles="stadia"]');
        assert.strictEqual(this.mapSettings.tileSource.leafletTilePreset, 'stadia');
        assert.strictEqual(this.mapSettings.tileSource.stadiaApiKey, 's', "with the company's key");

        await click('[data-test-layers-provider="google"]');
        assert.true(this.mapSettings.isGoogleMaps);
        assert.dom('[data-test-layers-row="tiles"]').doesNotExist('Google Maps has no tile choice');
    });

    test('custom tiles take a tile URL and refuse anything else', async function (assert) {
        this.mapSettings.applySettings({ leafletTileUrl: 'https://company.example/{z}/{x}/{y}.png', leafletDarkTileUrl: 'https://company.example/dark/{z}/{x}/{y}.png' });
        await render(hbs`<Map::LayersPanel />`);

        assert.deepEqual(pressed('data-test-layers-tiles'), ['custom'], "the company's custom tiles");
        assert.dom('[data-test-layers-tile-url="light"]').hasValue('https://company.example/{z}/{x}/{y}.png');

        await fillIn('[data-test-layers-tile-url="light"]', 'not a url');
        assert.dom('[data-test-layers-tile-url="light"]').hasAttribute('aria-invalid', 'true');
        assert.strictEqual(this.mapSettings.viewOverride, null, 'nothing saved');

        await fillIn('[data-test-layers-tile-url="light"]', 'https://mine.example/{z}/{x}/{y}.png');
        assert.dom('[data-test-layers-tile-url="light"]').hasAttribute('aria-invalid', 'false');
        assert.strictEqual(this.mapSettings.tileSource.leafletTileUrl, 'https://mine.example/{z}/{x}/{y}.png');
        assert.strictEqual(this.mapSettings.tileSource.leafletDarkTileUrl, '', "my light tiles don't take the company's dark ones");

        await click('[data-test-layers-tiles="osm"]');
        assert.dom('[data-test-layers-tile-url="light"]').doesNotExist();
        assert.strictEqual(this.mapSettings.tileSource.leafletTilePreset, 'osm');
    });
});
