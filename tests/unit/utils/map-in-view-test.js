import { module, test } from 'qunit';
import { centerPlacing, MIN_VISIBLE_WIDTH, pointOf, visibleMapStretch } from '@fleetbase/fleetops-engine/utils/map-in-view';

const AREA = { left: 72, right: 1378, top: 64, bottom: 857 };
const rect = (left, right, top = 64, bottom = 857) => ({ left, right, top, bottom });

module('Unit | Utility | map-in-view', function () {
    test('visibleMapStretch: the widest stretch the windows leave across the middle row', function (assert) {
        assert.deepEqual(visibleMapStretch(AREA, []), { left: 72, right: 1378, x: 725, y: 460.5 }, 'no windows: all of it');
        assert.deepEqual(visibleMapStretch(AREA, [rect(72, 719)]), { left: 719, right: 1378, x: 1048.5, y: 460.5 }, 'right of a window on the left');
        assert.deepEqual(visibleMapStretch(AREA, [rect(900, 1378)]).x, (72 + 900) / 2, 'left of a window on the right');
        assert.deepEqual(visibleMapStretch(AREA, [rect(400, 700), rect(72, 380)]).left, 700, 'in any order: the widest gap');
        assert.deepEqual(visibleMapStretch(AREA, [rect(72, 600), rect(500, 800)]).left, 800, 'overlapping windows are one');
        assert.deepEqual(visibleMapStretch(AREA, [rect(1300, 1378, 612, 845)]).right, 1378, 'a control column below the middle row leaves it');
        assert.deepEqual(visibleMapStretch(AREA, [rect(0, 2000, 10, 60)]).right, 1378, 'nor does a bar above it');
        assert.deepEqual(visibleMapStretch(AREA, [rect(-50, 30)]).left, 72, 'or one outside the area');
        assert.strictEqual(visibleMapStretch(AREA, [rect(72, 1378 - MIN_VISIBLE_WIDTH + 1)]), null, 'a maximized window leaves none wide enough');
        assert.strictEqual(visibleMapStretch(AREA, [rect(72, 1100)], 200).left, 1100, 'the width asked for');
    });

    test('centerPlacing: the centre that puts a point dx, dy px from the middle, at a zoom', function (assert) {
        const point = { lat: 1.3521, lng: 103.8198 };
        assert.deepEqual(centerPlacing(point, 16, 0, 0).lat.toFixed(9), point.lat.toFixed(9), 'no offset: the point itself');

        const center = centerPlacing(point, 16, 300, -40);
        assert.true(center.lng < point.lng, 'to show it right of the middle, the centre is west of it');
        assert.true(center.lat < point.lat, 'to show it above the middle, the centre is south of it');

        // 300px at zoom 16 is 300 / (256 * 2^16) of the world's 360°.
        assert.strictEqual((point.lng - center.lng).toFixed(9), ((300 / (256 * 2 ** 16)) * 360).toFixed(9));

        const back = centerPlacing(center, 16, -300, 40);
        assert.strictEqual(back.lat.toFixed(9), point.lat.toFixed(9), 'and back');
        assert.strictEqual(back.lng.toFixed(9), point.lng.toFixed(9));

        assert.true(Number.isFinite(centerPlacing({ lat: 89.9, lng: 0 }, 3, 0, 0).lat), 'the poles are clamped to the map');
    });

    test("pointOf: a record's location, else its latitude and longitude", function (assert) {
        assert.deepEqual(pointOf({ location: { coordinates: [103.8, 1.35] } }), { lat: 1.35, lng: 103.8 });
        assert.deepEqual(pointOf({ location: { coordinates: ['103.8', '1.35'] } }), { lat: 1.35, lng: 103.8 }, 'as strings too');
        assert.deepEqual(pointOf({ location: { coordinates: [0, 0] }, latitude: 1.2, longitude: 103.7 }), { lat: 1.2, lng: 103.7 }, 'a null island location is none');
        assert.deepEqual(pointOf({ latitude: '1.2', longitude: '103.7' }), { lat: 1.2, lng: 103.7 });
        assert.strictEqual(pointOf({ latitude: 0, longitude: 0 }), null);
        assert.strictEqual(pointOf({ latitude: null, longitude: 103.7 }), null, 'a missing latitude is none');
        assert.strictEqual(pointOf({ location: { coordinates: [103.8] } }), null);
        assert.strictEqual(pointOf({ location: { coordinates: ['x', 1] } }), null);
        assert.strictEqual(pointOf(null), null);
    });
});
