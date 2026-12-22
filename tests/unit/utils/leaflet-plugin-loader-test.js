import { module, test } from 'qunit';
import ensureLeafletPluginsReady, { resetLeafletPluginLoaderForTesting, whenLeafletReady } from '@fleetbase/fleetops-engine/utils/leaflet-plugin-loader';

function markLeafletPluginsReady(L) {
    L.Edit = {
        ...(L.Edit ?? {}),
        Marker: function MarkerEdit() {},
        Poly: function PolyEdit() {},
    };
    L.Control = {
        ...(L.Control ?? {}),
        Draw: function DrawControl() {},
    };
    L.Map = {
        ...(L.Map ?? {}),
        ContextMenu: function ContextMenu() {},
    };
}

/** The scripts load after `whenLeafletReady()` resolves, a few promise hops after the call. */
const afterPromises = () => new Promise((resolve) => setTimeout(resolve, 0));

const removePluginAssets = () =>
    Array.from(document.querySelectorAll('[data-fleetops-leaflet-plugin="true"], [data-fleetops-leaflet-plugin-stylesheet="true"]')).forEach((element) => element.remove());

function findScript(src) {
    return Array.from(document.scripts).find((script) => script.getAttribute('src') === src);
}

module('Unit | Utility | leaflet-plugin-loader', function (hooks) {
    hooks.beforeEach(function () {
        this.originalL = window.L;
        this.originalLeaflet = window.leaflet;
        this.originalFleetopsLeafletPluginsLoaded = window.fleetopsLeafletPluginsLoaded;
        this.basePath = 'test-leaflet';
        window.L = {};
        window.leaflet = undefined;
        // The app's own boot (and other tests) may have added the plugin scripts already.
        removePluginAssets();
        resetLeafletPluginLoaderForTesting();
    });

    hooks.afterEach(function () {
        removePluginAssets();
        window.L = this.originalL;
        window.leaflet = this.originalLeaflet;
        window.fleetopsLeafletPluginsLoaded = this.originalFleetopsLeafletPluginsLoaded;
        resetLeafletPluginLoaderForTesting();
    });

    test('it resolves immediately when Leaflet plugins are already present', async function (assert) {
        markLeafletPluginsReady(window.L);

        const L = await ensureLeafletPluginsReady({ basePath: this.basePath });

        assert.strictEqual(L, window.L);
        assert.strictEqual(window.leaflet, window.L);
        assert.strictEqual(document.querySelectorAll('[data-fleetops-leaflet-plugin="true"]').length, 0);
        assert.true(window.fleetopsLeafletPluginsLoaded);
    });

    test('it loads scripts once and waits for script load events before resolving', async function (assert) {
        assert.expect(6);

        const promiseA = ensureLeafletPluginsReady({ basePath: this.basePath, timeoutMs: 1000 });
        const promiseB = ensureLeafletPluginsReady({ basePath: this.basePath, timeoutMs: 1000 });

        assert.strictEqual(promiseA, promiseB);

        await afterPromises();
        const contextmenuScript = findScript('/test-leaflet/leaflet.contextmenu.js');
        assert.ok(contextmenuScript);
        assert.strictEqual(document.querySelectorAll('script[src="/test-leaflet/leaflet.contextmenu.js"]').length, 1);

        window.L.Map = { ContextMenu: function ContextMenu() {} };
        contextmenuScript.dispatchEvent(new Event('load'));
        await afterPromises();

        const drawScript = findScript('/test-leaflet/leaflet.draw-src.js');
        assert.ok(drawScript);
        assert.strictEqual(document.querySelectorAll('script[src="/test-leaflet/leaflet.draw-src.js"]').length, 1);

        markLeafletPluginsReady(window.L);
        drawScript.dispatchEvent(new Event('load'));

        const L = await promiseA;
        assert.strictEqual(L.Edit.Marker.name, 'MarkerEdit');
    });

    test('it rejects when a plugin script fails to load', async function (assert) {
        const promise = ensureLeafletPluginsReady({ basePath: this.basePath, timeoutMs: 1000 });
        await afterPromises();
        const contextmenuScript = findScript('/test-leaflet/leaflet.contextmenu.js');

        contextmenuScript.dispatchEvent(new Event('error'));

        await assert.rejects(promise, /Failed to load/);
        assert.false(window.fleetopsLeafletPluginsLoaded);
    });

    test('whenLeafletReady resolves at once with the Leaflet global, without polling', async function (assert) {
        const L = await whenLeafletReady();
        assert.strictEqual(L, window.L);
        assert.strictEqual(window.leaflet, window.L, 'both globals name it');

        window.L = undefined;
        window.leaflet = { fromLeafletGlobal: true };
        assert.strictEqual(await whenLeafletReady(), window.leaflet, 'a host that only sets `leaflet` works too');
        assert.strictEqual(window.L, window.leaflet);
    });

    test('whenLeafletReady rejects once the page has loaded without Leaflet', async function (assert) {
        window.L = undefined;
        window.leaflet = undefined;
        assert.strictEqual(document.readyState, 'complete', 'the test page has loaded');

        await assert.rejects(whenLeafletReady(), /Leaflet global is not available/);
    });
});
