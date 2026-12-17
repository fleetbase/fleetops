import { module, test } from 'qunit';
import RoutePreviewMap from '@fleetbase/fleetops-engine/components/ai/route-preview-map';

/** Google Maps as far as the preview's theme handling reaches. */
function stubGoogle(made) {
    class Map {
        constructor(element, options) {
            this.element = element;
            this.options = options;
            this.setOptionsCalls = [];
            made.push(this);
        }

        setOptions(options) {
            this.setOptionsCalls.push(options);
        }
    }

    return {
        maps: {
            MapTypeId: { ROADMAP: 'roadmap' },
            event: { removeListener() {} },
            importLibrary: () => Promise.resolve({ Map }),
        },
    };
}

/** A preview without rendering, its Google map already made in `theme`. */
function preview({ mapId = '', theme = 'light' } = {}) {
    const mapSettings = { googleMapsMapId: mapId, resolvedMapTheme: theme, googleMapsMapType: 'roadmap' };
    const instance = Object.create(RoutePreviewMap.prototype);
    Object.defineProperty(instance, 'mapSettings', { value: mapSettings });
    Object.defineProperty(instance, 'center', { value: { lat: 1, lng: 2 } });
    Object.assign(instance, { googleMarkers: [], googlePolylines: [], googleListeners: [], drawn: 0 });
    instance.drawGoogleRoute = async () => instance.drawn++;
    return { instance, mapSettings };
}

module('Unit | Component | ai/route-preview-map (theme)', function (hooks) {
    hooks.beforeEach(function () {
        this.google = window.google;
        this.made = [];
        window.google = stubGoogle(this.made);
        this.element = document.createElement('div');
    });

    hooks.afterEach(function () {
        window.google = this.google;
    });

    test('a map is made with the theme it is in, colorScheme only with a Map ID', async function (assert) {
        const plain = preview({ theme: 'dark' }).instance;
        await plain.createGoogleMap(this.element);
        assert.strictEqual(this.made[0].options.colorScheme, undefined);
        assert.strictEqual(plain.googleMapTheme, 'dark');
        assert.true(this.made[0].options.styles.length > 0, 'dark styles');

        const withId = preview({ mapId: 'abc', theme: 'dark' }).instance;
        await withId.createGoogleMap(this.element);
        assert.strictEqual(this.made[1].options.mapId, 'abc');
        assert.strictEqual(this.made[1].options.colorScheme, 'DARK');
    });

    test('without a Map ID a theme flip restyles the same map', async function (assert) {
        const { instance, mapSettings } = preview();
        await instance.themeChanged();
        assert.strictEqual(this.made.length, 0, 'no map yet, nothing to do');

        await instance.createGoogleMap(this.element);
        const map = instance.googleMap;
        mapSettings.resolvedMapTheme = 'dark';
        await instance.themeChanged();

        assert.strictEqual(instance.googleMap, map, 'the same map');
        assert.strictEqual(map.setOptionsCalls.length, 2, 'restyled');
        assert.strictEqual(instance.drawn, 0);
    });

    test('a Map ID map is made again in its element when the theme flips, and the route is drawn on it', async function (assert) {
        const { instance, mapSettings } = preview({ mapId: 'abc' });
        await instance.createGoogleMap(this.element);
        this.element.appendChild(document.createElement('span'));
        const first = instance.googleMap;
        const traffic = { setMap: (map) => (traffic.map = map) };
        instance.googleTrafficLayer = traffic;

        await instance.themeChanged();
        assert.strictEqual(instance.googleMap, first, 'same theme: kept');

        mapSettings.resolvedMapTheme = 'dark';
        await instance.themeChanged();

        assert.notStrictEqual(instance.googleMap, first, 'made again');
        assert.strictEqual(instance.googleMap.element, this.element, 'in the same element');
        assert.strictEqual(this.element.childElementCount, 0, 'the old map is gone from it');
        assert.strictEqual(instance.googleMap.options.colorScheme, 'DARK');
        assert.strictEqual(instance.googleMapTheme, 'dark');
        assert.strictEqual(traffic.map, null, 'the old layers leave');
        assert.strictEqual(instance.drawn, 1, 'the route is drawn again, not calculated again');
    });

    test('a preview torn down while the map library loads makes no map', async function (assert) {
        const { instance } = preview({ mapId: 'abc' });
        Object.defineProperty(instance, 'isDestroying', { value: true });
        await instance.createGoogleMap(this.element);
        assert.strictEqual(this.made.length, 0);
        assert.notOk(instance.googleMap);
    });
});
