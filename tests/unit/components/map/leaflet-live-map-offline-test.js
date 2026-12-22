import { module, test } from 'qunit';
import LeafletLiveMap from '@fleetbase/fleetops-engine/components/map/leaflet-live-map';

/** A live map without rendering: only what the offline chip reads. */
function liveMap({ isIdle = true, drivers = [], mapManager = {}, map = null } = {}) {
    const instance = Object.create(LeafletLiveMap.prototype);
    Object.defineProperty(instance, 'load', { value: { isIdle } });
    Object.defineProperty(instance, 'drivers', { value: drivers });
    Object.defineProperty(instance, 'mapManager', { value: mapManager });
    Object.defineProperty(instance, 'map', { value: map });
    return instance;
}

const at = (lat, lng, online = false) => ({ online, location: { type: 'Point', coordinates: [lng, lat] } });
// `showLastKnownPositions` is an @action: a getter that binds it to the instance.
const showLastKnownPositions = (instance) => instance.showLastKnownPositions();

module('Unit | Component | map/leaflet-live-map (offline fleet, K10)', function () {
    test('the chip shows only when drivers are loaded and none is online', function (assert) {
        assert.strictEqual(liveMap({ isIdle: false, drivers: [at(1, 1)] }).offlineFleet, null, 'not while loading');
        assert.strictEqual(liveMap().offlineFleet, null, 'not without drivers');
        assert.strictEqual(liveMap({ drivers: [at(1, 1), at(2, 2, true)] }).offlineFleet, null, 'not with one online');
        assert.deepEqual(liveMap({ drivers: [at(1, 1), at(2, 2)] }).offlineFleet, { offline: 2 });
    });

    test('"Show last known positions" fits the map to the drivers', function (assert) {
        const fits = [];
        const viaManager = liveMap({ drivers: [at(1, 2), at(3, 4)], mapManager: { adapter: {}, fitBounds: (...args) => fits.push(['manager', ...args]) } });
        assert.true(showLastKnownPositions(viaManager));
        assert.deepEqual(fits[0][1], [
            [1, 2],
            [3, 4],
        ]);

        const viaMap = liveMap({ drivers: [at(1, 2)], map: { fitBounds: (...args) => fits.push(['map', ...args]) } });
        assert.true(showLastKnownPositions(viaMap));
        assert.strictEqual(fits[1][0], 'map', 'without an adapter, the map itself');

        assert.true(showLastKnownPositions(liveMap({ drivers: [at(1, 2)] })), 'no map yet is not an error');
        assert.false(showLastKnownPositions(liveMap({ drivers: [{ location: null }] })), 'nothing to fit');
    });
});
